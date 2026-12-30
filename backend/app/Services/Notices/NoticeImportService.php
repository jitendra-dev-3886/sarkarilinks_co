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
            $body = $notice->summary ?: 'Draft imported for manual verification. Review the official notification before publishing.';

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
                'details' => array_filter([
                    'advertisement_number' => $notice->advertisement_number,
                    'total_vacancies' => $notice->total_vacancies,
                    'qualification' => $notice->qualification,
                    'age_limit' => $notice->age_limit,
                    'application_fee' => $notice->application_fee,
                    'selection_process' => $notice->selection_process,
                    'official_pdf_url' => $notice->official_pdf_url,
                ]),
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
}
