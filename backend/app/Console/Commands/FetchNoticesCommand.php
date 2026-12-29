<?php

namespace App\Console\Commands;

use App\Models\NoticeSource;
use App\Services\Notices\NoticeDiscoveryService;
use Illuminate\Console\Command;

class FetchNoticesCommand extends Command
{
    protected $signature = 'notices:fetch {--source= : Fetch a single source ID} {--dry-run : Preview discovered items without saving}';

    protected $description = 'Fetch permitted government notice sources and store discovered notices as pending verification (never auto-publishes).';

    public function handle(NoticeDiscoveryService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sourceId = $this->option('source');

        $query = NoticeSource::query();
        if ($sourceId !== null) {
            $query->where('id', (int) $sourceId);
        } else {
            $active = NoticeSource::where('is_active', true)->get();
            $eligible = $active->filter(fn (NoticeSource $s) => $s->isPermittedForFetch());
            $pending = $active->where('permission_status', 'pending')->count();
            $disallowed = $active->where('robots_status', 'disallowed')->count();
            $unknownRobots = $active->where('permission_status', 'approved')->where('robots_status', 'unknown')->count();
            $this->line("Active={$active->count()} Eligible={$eligible->count()} Pending={$pending} Disallowed={$disallowed} RobotsUnknown={$unknownRobots}");
            $query->where('is_active', true)->where('permission_status', 'approved')->where('robots_status', 'allowed');
        }

        $sources = $query->orderBy('priority')->get();
        if ($sources->isEmpty()) {
            $this->info('No eligible active sources found.');

            return self::SUCCESS;
        }

        $ok = 0;
        $failed = 0;
        foreach ($sources as $source) {
            $result = $service->fetchSource($source, $dryRun);
            $label = $dryRun ? '[DRY-RUN] ' : '';
            if ($result['status'] === 'success') {
                $ok++;
                $this->info("{$label}{$source->name}: found={$result['items_found']} created={$result['items_created']} duplicates={$result['duplicates_skipped']}");
            } else {
                $failed++;
                $this->warn("{$label}{$source->name}: {$result['status']} - {$result['error']}");
            }
        }

        $this->line("Summary: {$ok} succeeded, {$failed} failed/skipped.");

        return self::SUCCESS;
    }
}
