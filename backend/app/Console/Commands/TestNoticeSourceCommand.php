<?php

namespace App\Console\Commands;

use App\Models\NoticeSource;
use App\Services\Notices\NoticeDiscoveryService;
use Illuminate\Console\Command;

class TestNoticeSourceCommand extends Command
{
    protected $signature = 'notices:test-source {id : Notice source ID}';

    protected $description = 'Test source connectivity and parsing without writing discovered notices.';

    public function handle(NoticeDiscoveryService $service): int
    {
        $source = NoticeSource::find($this->argument('id'));
        if (! $source) {
            $this->error('Notice source not found.');

            return self::FAILURE;
        }

        $result = $service->fetchSource($source, true);
        $this->line("Status: {$result['status']}");
        $this->line("Found: {$result['items_found']}");
        $this->line("Would create: {$result['items_created']}");
        $this->line("Duplicates: {$result['duplicates_skipped']}");
        if ($result['error']) {
            $this->warn("Error: {$result['error']}");
        }

        return $result['status'] === 'success' ? self::SUCCESS : self::FAILURE;
    }
}
