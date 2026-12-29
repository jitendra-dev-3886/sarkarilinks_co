<?php

namespace App\Console\Commands;

use App\Models\NoticeSource;
use App\Services\Notices\NoticeUrlGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class CheckNoticeSourcesCommand extends Command
{
    protected $signature = 'notices:check-sources {--source= : Check a single source ID}';

    protected $description = 'Safely preflight-check robots.txt and HTTPS reachability for notice sources (never auto-approves permission_status).';

    public function handle(NoticeUrlGuard $urlGuard): int
    {
        $query = NoticeSource::query()->orderBy('priority')->orderBy('id');
        if ($sourceId = $this->option('source')) {
            $query->where('id', (int) $sourceId);
        }

        $sources = $query->get();
        if ($sources->isEmpty()) {
            $this->info('No notice sources found.');

            return self::SUCCESS;
        }

        $counts = ['allowed' => 0, 'disallowed' => 0, 'unknown' => 0, 'failed' => 0];
        foreach ($sources as $source) {
            if (! $urlGuard->isAllowedPublicHttpsUrl($source->base_url)) {
                $source->update(['last_error' => 'Blocked non-public or non-HTTPS source URL.']);
                $counts['failed']++;
                $this->warn("{$source->name}: failed (blocked URL)");

                continue;
            }

            $parts = parse_url($source->base_url);
            $robotsUrl = 'https://'.$parts['host'].'/robots.txt';
            $path = $parts['path'] ?? '/';

            try {
                $response = Http::timeout(10)
                    ->connectTimeout(5)
                    ->withOptions(['allow_redirects' => false])
                    ->get($robotsUrl);

                if ($response->status() === 404) {
                    $status = 'unknown';
                    $note = 'No robots.txt found (404); manual review required.';
                } elseif ($response->successful()) {
                    $disallowed = $this->isPathDisallowed($response->body(), $path);
                    $status = $disallowed ? 'disallowed' : 'allowed';
                    $note = $disallowed ? 'Path disallowed by robots.txt.' : null;
                } else {
                    $status = 'unknown';
                    $note = 'robots.txt returned HTTP '.$response->status().'; manual review required.';
                }

                $source->update([
                    'robots_status' => $status,
                    'last_error' => $note,
                ]);
                $counts[$status]++;
                $this->line("{$source->name}: robots={$status} permission={$source->permission_status}".($note ? " ({$note})" : ''));
            } catch (Throwable $exception) {
                $source->update(['last_error' => mb_substr('Preflight failed: '.$exception->getMessage(), 0, 500)]);
                $counts['failed']++;
                $this->warn("{$source->name}: failed ({$exception->getMessage()})");
            }
        }

        $this->info("Summary: allowed={$counts['allowed']} disallowed={$counts['disallowed']} unknown={$counts['unknown']} failed={$counts['failed']}");

        return self::SUCCESS;
    }

    private function isPathDisallowed(string $robotsBody, string $path): bool
    {
        $inWildcard = false;
        foreach (preg_split('/\r\n|\r|\n/', $robotsBody) ?: [] as $line) {
            $clean = trim(explode('#', $line)[0]);
            if ($clean === '') {
                continue;
            }
            if (stripos($clean, 'User-agent:') === 0) {
                $agent = trim(substr($clean, 11));
                $inWildcard = ($agent === '*');

                continue;
            }
            if ($inWildcard && stripos($clean, 'Disallow:') === 0) {
                $rule = trim(substr($clean, 9));
                if ($rule !== '' && str_starts_with($path, $rule)) {
                    return true;
                }
            }
        }

        return false;
    }
}
