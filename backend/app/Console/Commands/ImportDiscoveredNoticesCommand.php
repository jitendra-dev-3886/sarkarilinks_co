<?php

namespace App\Console\Commands;

use App\Models\DiscoveredNotice;
use App\Services\Notices\NoticeImportService;
use Illuminate\Console\Command;

class ImportDiscoveredNoticesCommand extends Command
{
    protected $signature = 'notices:import {--limit=50 : Maximum number of notices to import as draft}';

    protected $description = 'Import discovered notices strictly as drafts (never approves or publishes).';

    public function handle(NoticeImportService $importer): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));
        $notices = DiscoveredNotice::query()
            ->whereNull('content_id')
            ->where('verification_status', '!=', 'rejected')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $count = 0;
        foreach ($notices as $notice) {
            $importer->importAsDraft($notice);
            $count++;
        }

        $this->info("Imported {$count} discovered notice(s) strictly as draft.");

        return self::SUCCESS;
    }
}
