<?php

namespace App\Services\Notices;

use App\Models\DiscoveredNotice;
use App\Models\NoticeFetchLog;
use App\Models\NoticeSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class NoticeDiscoveryService
{
    public const MAX_PDF_EXTRACTIONS_PER_SOURCE = 3;

    public function __construct(
        private readonly NoticeUrlGuard $urlGuard,
        private readonly NoticeParserService $parser,
        private readonly NoticeDeduplicationService $dedupe,
        private readonly NoticePdfExtractor $pdfExtractor,
    ) {}

    /**
     * @return array{status: string, items_found: int, items_created: int, duplicates_skipped: int, error: ?string}
     */
    public function fetchSource(NoticeSource $source, bool $dryRun = false): array
    {
        if (! $source->isPermittedForFetch()) {
            return ['status' => 'skipped', 'items_found' => 0, 'items_created' => 0, 'duplicates_skipped' => 0, 'error' => 'Source is inactive or not permitted.'];
        }
        if (! $this->urlGuard->isAllowedPublicHttpsUrl($source->base_url)) {
            $error = 'Blocked non-public or non-HTTPS source URL.';
            if (! $dryRun) {
                $source->update(['last_fetched_at' => now(), 'last_error' => $error]);
                NoticeFetchLog::create([
                    'notice_source_id' => $source->id,
                    'status' => 'failed',
                    'error_message' => $error,
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);
            }

            return ['status' => 'failed', 'items_found' => 0, 'items_created' => 0, 'duplicates_skipped' => 0, 'error' => $error];
        }

        $log = $dryRun ? null : NoticeFetchLog::create([
            'notice_source_id' => $source->id,
            'status' => 'started',
            'started_at' => now(),
        ]);

        try {
            $response = Http::timeout(15)
                ->connectTimeout(8)
                ->withOptions(['allow_redirects' => false])
                ->get($source->base_url);

            if ($response->failed() || strlen($response->body()) > 2 * 1024 * 1024) {
                throw new \RuntimeException('Source returned HTTP '.$response->status().' or exceeded size limit.');
            }

            $parsed = $this->parser->parse($response->body(), $source->fetch_method, $source->category, $source->name, $source->base_url, $source->configuration);
            $created = 0;
            $duplicates = 0;
            $pdfExtractions = 0;

            foreach ($parsed as $item) {
                $discoveryUrl = (string) ($item['discovery_url'] ?? '');
                if (! $this->urlGuard->isAllowedPublicHttpsUrl($discoveryUrl)) {
                    continue;
                }
                $evidence = is_array($item['verification_evidence'] ?? null) ? $item['verification_evidence'] : null;
                $pdfUrl = $item['official_pdf_url'] ?? null;
                if (! $dryRun && $pdfUrl && $pdfExtractions < self::MAX_PDF_EXTRACTIONS_PER_SOURCE && $this->urlGuard->isAllowedPublicHttpsUrl($pdfUrl)) {
                    $pdfExtractions++;
                    $pdfResult = $this->pdfExtractor->downloadAndExtract($pdfUrl);
                    if ($pdfResult['ok'] && $pdfResult['text']) {
                        $pdfFields = $this->pdfExtractor->extractFields($pdfResult['text']);
                        foreach (['advertisement_number', 'total_vacancies', 'application_start_date', 'application_closing_date'] as $field) {
                            if (empty($item[$field]) && ! empty($pdfFields[$field])) {
                                $item[$field] = $pdfFields[$field];
                            }
                        }
                        $evidence = array_merge($evidence ?? [], [
                            'pdf_extracted' => true,
                            'is_expired' => (bool) ($pdfFields['is_expired'] ?? false),
                        ]);
                    } else {
                        $evidence = array_merge($evidence ?? [], [
                            'pdf_extracted' => false,
                            'pdf_error' => $pdfResult['error'],
                        ]);
                    }
                }
                $normalizedUrl = $this->urlGuard->normalize($discoveryUrl);
                $normalizedTitle = $this->dedupe->normalizeTitle((string) $item['title']);
                $hash = $this->dedupe->hash($normalizedUrl, $item['advertisement_number'] ?? null, $normalizedTitle);

                $existing = DiscoveredNotice::where('dedupe_hash', $hash)->first();
                if ($existing) {
                    if (! $dryRun) {
                        $existingEvidence = is_array($existing->verification_evidence) ? $existing->verification_evidence : [];
                        $existingEvidence['last_seen_at'] = now()->toIso8601String();
                        $existing->update(['verification_evidence' => $existingEvidence]);
                    }
                    $duplicates++;

                    continue;
                }

                $possibleDup = $this->dedupe->findPossibleDuplicate(
                    $normalizedTitle,
                    $item['organization'] ?? null,
                    (string) $item['category'],
                    $hash
                );

                $isOfficialSource = $source->source_type === 'official_government' && $this->urlGuard->isLikelyOfficialHost($discoveryUrl);
                $officialUrl = $isOfficialSource ? $discoveryUrl : null;
                $missing = $this->parser->detectMissingFields(array_merge($item, ['official_url' => $officialUrl]));

                if (! $dryRun) {
                    DiscoveredNotice::create([
                        'notice_source_id' => $source->id,
                        'title' => $item['title'],
                        'normalized_title' => $normalizedTitle,
                        'organization' => $item['organization'] ?? $source->name,
                        'category' => $item['category'],
                        'summary' => $item['summary'] ?? null,
                        'advertisement_number' => $item['advertisement_number'] ?? null,
                        'total_vacancies' => $item['total_vacancies'] ?? null,
                        'qualification' => $item['qualification'] ?? null,
                        'application_closing_date' => $item['application_closing_date'] ?? null,
                        'discovery_url' => $discoveryUrl,
                        'normalized_discovery_url' => $normalizedUrl,
                        'official_source_name' => $isOfficialSource ? $source->name : null,
                        'official_url' => $officialUrl,
                        'official_pdf_url' => $item['official_pdf_url'] ?? null,
                        'dedupe_hash' => $hash,
                        'possible_duplicate_of_id' => $possibleDup?->id,
                        'verification_status' => 'pending',
                        'verification_evidence' => $evidence,
                        'missing_fields' => $missing,
                        'discovered_at' => now(),
                    ]);
                }
                $created++;
            }

            if (! $dryRun) {
                $source->update(['last_fetched_at' => now(), 'last_success_at' => now(), 'last_error' => null]);
                $log?->update([
                    'status' => 'success',
                    'items_found' => count($parsed),
                    'items_created' => $created,
                    'duplicates_skipped' => $duplicates,
                    'finished_at' => now(),
                ]);
                DB::table('audit_logs')->insert([
                    'id' => (string) Str::ulid(),
                    'actor_id' => null,
                    'action' => 'notice_source.fetched',
                    'target_type' => 'notice_source',
                    'target_id' => (string) $source->id,
                    'after' => json_encode(['items_found' => count($parsed), 'items_created' => $created, 'duplicates_skipped' => $duplicates]),
                    'created_at' => now(),
                ]);
            }

            return ['status' => 'success', 'items_found' => count($parsed), 'items_created' => $created, 'duplicates_skipped' => $duplicates, 'error' => null];
        } catch (Throwable $exception) {
            if (! $dryRun) {
                $source->update(['last_fetched_at' => now(), 'last_error' => mb_substr($exception->getMessage(), 0, 500)]);
                $log?->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($exception->getMessage(), 0, 500),
                    'finished_at' => now(),
                ]);
            }

            return ['status' => 'failed', 'items_found' => 0, 'items_created' => 0, 'duplicates_skipped' => 0, 'error' => $exception->getMessage()];
        }
    }
}
