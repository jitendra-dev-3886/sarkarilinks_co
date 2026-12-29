<?php

namespace App\Console\Commands;

use App\Models\DiscoveredNotice;
use App\Services\Notices\NoticeUrlGuard;
use Illuminate\Console\Command;

class VerifyDiscoveredNoticesCommand extends Command
{
    protected $signature = 'notices:verify {--limit=50 : Maximum pending notices to evaluate}';

    protected $description = 'Evaluate pending discovered notices for official-source evidence (never auto-verifies, approves, or publishes).';

    public function handle(NoticeUrlGuard $urlGuard): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));
        $pending = DiscoveredNotice::query()
            ->where('verification_status', 'pending')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $flaggedPartial = 0;
        $keptPending = 0;
        foreach ($pending as $notice) {
            $hasOfficialCandidate = ! empty($notice->official_url) && $urlGuard->isLikelyOfficialHost($notice->official_url);
            $hasAdvNo = ! empty($notice->advertisement_number);
            // Never mark verified solely by domain suffix; require explicit manual admin verification.
            if ($hasOfficialCandidate && $hasAdvNo) {
                $notice->update([
                    'verification_status' => 'partially_verified',
                    'verification_method' => 'automated_evidence_check',
                    'verification_evidence' => [
                        'official_host_candidate' => true,
                        'has_advertisement_number' => true,
                        'requires_admin_confirmation' => true,
                    ],
                ]);
                $flaggedPartial++;
            } else {
                $keptPending++;
            }
        }

        $this->info("Evaluated {$pending->count()} notice(s): {$flaggedPartial} partially_verified (awaiting admin confirmation), {$keptPending} remain pending.");

        return self::SUCCESS;
    }
}
