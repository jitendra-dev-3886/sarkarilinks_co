<?php

namespace App\Console\Commands;

use App\Domain\Content\Content;
use App\Models\DiscoveredNotice;
use App\Services\Notices\NoticeImportService;
use Illuminate\Console\Command;

class RepairDiscoveredDraftsCommand extends Command
{
    protected $signature = 'notices:repair-drafts {--apply : Apply repairs (without this flag, runs in read-only dry-run mode)}';

    protected $description = 'Safely remap legacy detail keys on DRAFT contents linked to discovered notices without overwriting manual edits.';

    private const ALLOWED_KEYS = [
        'vacancies',
        'eligibility',
        'fees',
        'important_dates',
        'application_process',
        'benefits',
        'exam_details',
    ];

    public function handle(NoticeImportService $importer): int
    {
        $apply = (bool) $this->option('apply');
        $notices = DiscoveredNotice::query()->whereNotNull('content_id')->get();

        $repaired = 0;
        $skipped = 0;
        foreach ($notices as $notice) {
            $content = Content::find($notice->content_id);
            if (! $content || $content->status->value !== 'draft') {
                $skipped++;

                continue;
            }

            $current = is_array($content->details) ? $content->details : [];
            $mapped = $importer->mapDetails($notice);

            $updated = [];
            foreach (self::ALLOWED_KEYS as $key) {
                $existingVal = isset($current[$key]) ? trim((string) $current[$key]) : '';
                if ($existingVal !== '') {
                    $updated[$key] = $current[$key];
                } elseif (! empty($mapped[$key])) {
                    $updated[$key] = $mapped[$key];
                }
            }

            if ($updated === $current) {
                $skipped++;

                continue;
            }

            if ($apply) {
                $content->update(['details' => $updated]);
            }
            $repaired++;
        }

        $mode = $apply ? 'APPLIED' : 'DRY-RUN';
        $this->info("[{$mode}] Repaired: {$repaired} draft(s), Skipped: {$skipped}.");

        return self::SUCCESS;
    }
}
