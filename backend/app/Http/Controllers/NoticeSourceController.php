<?php

namespace App\Http\Controllers;

use App\Models\NoticeSource;
use App\Services\Notices\GovernmentSourceDirectory;
use App\Services\Notices\NoticeDiscoveryService;
use App\Services\Notices\NoticeUrlGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class NoticeSourceController extends Controller
{
    public function index()
    {
        return [
            'data' => NoticeSource::withCount([
                'fetchLogs as failed_fetches_count' => fn ($query) => $query->where('status', 'failed'),
            ])->orderBy('priority')->orderBy('name')->get(),
        ];
    }

    public function store(Request $request, NoticeUrlGuard $urlGuard)
    {
        $input = $this->validateSource($request);
        abort_unless($urlGuard->isAllowedPublicHttpsUrl($input['base_url']), 422, 'Source URL must be a valid public HTTPS URL.');

        $source = NoticeSource::create($input);
        $this->audit($request->user()->id, 'notice_source.created', $source->id, ['name' => $source->name, 'source_type' => $source->source_type]);

        return response()->json(['data' => $source], 201);
    }

    public function update(Request $request, NoticeSource $noticeSource, NoticeUrlGuard $urlGuard)
    {
        $input = $this->validateSource($request, true);
        if (isset($input['base_url'])) {
            abort_unless($urlGuard->isAllowedPublicHttpsUrl($input['base_url']), 422, 'Source URL must be a valid public HTTPS URL.');
        }

        $noticeSource->update($input);
        $this->audit($request->user()->id, 'notice_source.updated', $noticeSource->id, ['is_active' => $noticeSource->is_active]);

        return ['data' => $noticeSource->fresh()];
    }

    public function test(NoticeSource $noticeSource, NoticeDiscoveryService $service)
    {
        return ['data' => $service->fetchSource($noticeSource, true)];
    }

    public function logs(NoticeSource $noticeSource)
    {
        return ['data' => $noticeSource->fetchLogs()->latest('started_at')->limit(50)->get()];
    }

    public function directory(GovernmentSourceDirectory $directory)
    {
        $existingUrls = NoticeSource::pluck('base_url')->all();
        $items = array_map(
            fn (array $entry) => [...$entry, 'already_imported' => in_array($entry['base_url'], $existingUrls, true)],
            $directory->all()
        );

        return ['data' => $items, 'total' => count($items)];
    }

    public function importDirectory(Request $request, GovernmentSourceDirectory $directory, NoticeUrlGuard $urlGuard)
    {
        $input = $request->validate([
            'urls' => ['nullable', 'array'],
            'urls.*' => ['string', 'max:2048'],
        ]);

        $selectedUrls = $input['urls'] ?? null;
        $imported = 0;
        $skipped = 0;

        foreach ($directory->all() as $entry) {
            if ($selectedUrls !== null && ! in_array($entry['base_url'], $selectedUrls, true)) {
                continue;
            }
            if (NoticeSource::where('base_url', $entry['base_url'])->exists()) {
                $skipped++;

                continue;
            }
            if (! $urlGuard->isAllowedPublicHttpsUrl($entry['base_url'])) {
                $skipped++;

                continue;
            }
            NoticeSource::create([
                'name' => $entry['name'],
                'base_url' => $entry['base_url'],
                'source_type' => $entry['source_type'],
                'category' => $entry['category'],
                'fetch_method' => $entry['fetch_method'],
                'fetch_interval' => 360,
                'priority' => 5,
                'is_active' => false,
                'robots_status' => 'unknown',
                'permission_status' => 'pending',
                'configuration' => [
                    'group' => $entry['group'],
                    'supported_categories' => $entry['supported_categories'],
                    'endpoint_status' => $entry['endpoint_status'],
                ],
            ]);
            $imported++;
        }

        $this->audit($request->user()->id, 'notice_source.bulk_imported', 0, ['imported' => $imported, 'skipped' => $skipped]);

        return response()->json(['data' => ['imported' => $imported, 'skipped' => $skipped]], 201);
    }

    private function validateSource(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:255'],
            'base_url' => [$req, 'url:https', 'max:2048'],
            'source_type' => [$req, Rule::in(['official_government', 'competitor', 'rss', 'api', 'html'])],
            'category' => ['nullable', Rule::in(['jobs', 'results', 'admit-cards', 'answer-keys', 'syllabus', 'admissions', 'certificate-verification', 'schemes', 'scholarships'])],
            'fetch_method' => [$req, Rule::in(['rss', 'api', 'html'])],
            'fetch_interval' => ['sometimes', 'integer', 'min:15', 'max:10080'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'is_active' => ['sometimes', 'boolean'],
            'robots_status' => ['sometimes', Rule::in(['allowed', 'disallowed', 'unknown'])],
            'permission_status' => ['sometimes', Rule::in(['approved', 'pending', 'denied'])],
            'configuration' => ['nullable', 'array'],
        ]);
    }

    private function audit(int $actorId, string $action, int $targetId, array $metadata): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::ulid(),
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => 'notice_source',
            'target_id' => (string) $targetId,
            'after' => json_encode($metadata),
            'created_at' => now(),
        ]);
    }
}
