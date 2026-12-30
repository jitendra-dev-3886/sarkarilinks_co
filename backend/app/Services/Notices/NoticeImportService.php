<?php

namespace App\Services\Notices;

use App\Domain\Content\Content;
use App\Domain\Content\ContentStatus;
use App\Models\DiscoveredNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NoticeImportService
{
    /**
     * Strictly imports a discovered notice as a DRAFT. Never approves or publishes.
     */
    public function importAsDraft(DiscoveredNotice $notice, ?int $actorId = null): Content
    {
        if ($notice->content_id && $existing = Content::find($notice->content_id)) {
            return $existing;
        }

        return DB::transaction(function () use ($notice, $actorId) {
            $baseSlug = Str::slug(mb_substr($notice->title, 0, 140)) ?: 'notice-'.$notice->id;
            $slug = $baseSlug;
            $suffix = 1;
            while (Content::where('type', $notice->category)->where('locale', 'en')->where('slug', $slug)->exists()) {
                $slug = $baseSlug.'-'.$suffix++;
            }

            $sourceUrl = $notice->official_url ?: $notice->discovery_url;
            $body = $this->buildBody($notice);
            $details = $this->mapDetails($notice);

            $content = Content::create([
                'type' => $notice->category,
                'locale' => 'en',
                'slug' => $slug,
                'title' => mb_substr($notice->title, 0, 255),
                'summary' => mb_substr($notice->summary ?: $notice->title, 0, 2000),
                'body' => $body,
                'organization' => $notice->organization ?: 'Government Authority',
                'source_url' => $sourceUrl,
                'closing_date' => $notice->application_closing_date,
                'status' => ContentStatus::Draft->value,
                'author_id' => $actorId,
                'verified_at' => null,
                'published_at' => null,
                'details' => $details,
            ]);

            $notice->update(['content_id' => $content->id]);

            DB::table('audit_logs')->insert([
                'id' => (string) Str::ulid(),
                'actor_id' => $actorId,
                'action' => 'discovered_notice.imported_draft',
                'target_type' => 'discovered_notice',
                'target_id' => (string) $notice->id,
                'after' => json_encode(['content_id' => $content->id, 'status' => 'draft']),
                'created_at' => now(),
            ]);

            return $content;
        });
    }

    /**
     * Map DiscoveredNotice fields strictly to CMS-supported details keys.
     *
     * @return array<string, string>
     */
    public function mapDetails(DiscoveredNotice $notice): array
    {
        $eligibilityParts = array_filter([
            $notice->qualification ? 'Qualification: '.$notice->qualification : null,
            $notice->age_limit ? 'Age limit: '.$notice->age_limit : null,
        ]);

        $dateParts = array_filter([
            $notice->application_start_date ? 'Application start: '.$notice->application_start_date->toDateString() : null,
            $notice->application_closing_date ? 'Application closing: '.$notice->application_closing_date->toDateString() : null,
        ]);

        return array_filter([
            'vacancies' => $notice->total_vacancies ?: null,
            'eligibility' => $eligibilityParts ? implode("\n", $eligibilityParts) : null,
            'fees' => $notice->application_fee ?: null,
            'important_dates' => $dateParts ? implode("\n", $dateParts) : null,
            'application_process' => $notice->important_instructions ?: null,
            'exam_details' => $notice->selection_process ?: null,
        ], fn (?string $value) => $value !== null && trim($value) !== '');
    }

    private function buildBody(DiscoveredNotice $notice): string
    {
        $parts = [
            $notice->summary ?: 'Draft imported for manual verification. Review the official notification before publishing.',
        ];
        if ($notice->advertisement_number) {
            $parts[] = 'Advertisement No: '.$notice->advertisement_number;
        }
        if ($notice->official_pdf_url) {
            $parts[] = 'Official PDF: '.$notice->official_pdf_url;
        }

        return implode("\n\n", $parts);
    }
}
