<?php

namespace App\Http\Controllers;

use App\Models\DiscoveredNotice;
use App\Models\NoticeSource;
use App\Services\Notices\NoticeImportService;
use App\Services\Notices\NoticeUrlGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DiscoveredNoticeController extends Controller
{
    public function summary()
    {
        return [
            'data' => [
                'total_sources' => NoticeSource::count(),
                'active_sources' => NoticeSource::where('is_active', true)->count(),
                'failed_sources' => NoticeSource::whereNotNull('last_error')->count(),
                'discovered_notices' => DiscoveredNotice::count(),
                'pending_verification' => DiscoveredNotice::where('verification_status', 'pending')->count(),
                'verified_notices' => DiscoveredNotice::where('verification_status', 'verified')->count(),
                'partially_verified_notices' => DiscoveredNotice::where('verification_status', 'partially_verified')->count(),
                'rejected_notices' => DiscoveredNotice::where('verification_status', 'rejected')->count(),
                'duplicate_warnings' => DiscoveredNotice::whereNotNull('possible_duplicate_of_id')->count(),
            ],
        ];
    }

    public function index(Request $request)
    {
        $query = DiscoveredNotice::with(['source:id,name,source_type', 'content:id,slug,status', 'verifier:id,name'])->latest('discovered_at');
        if ($status = $request->query('verification_status')) {
            $query->where('verification_status', $status);
        }
        if ($category = $request->query('category')) {
            $query->where('category', $category);
        }

        return $query->paginate(25);
    }

    public function verify(Request $request, DiscoveredNotice $discoveredNotice, NoticeUrlGuard $urlGuard)
    {
        $input = $request->validate([
            'verification_status' => ['required', Rule::in(['verified', 'partially_verified', 'not_verified', 'rejected'])],
            'official_source_name' => ['nullable', 'string', 'max:255'],
            'official_url' => ['nullable', 'url:https', 'max:2048'],
            'official_pdf_url' => ['nullable', 'url:https', 'max:2048'],
            'verification_notes' => ['required', 'string', 'max:2000'],
        ]);

        if ($input['verification_status'] === 'verified') {
            abort_if(empty($input['official_url']), 422, 'An official HTTPS URL is required to verify a notice.');
            abort_unless($urlGuard->isAllowedPublicHttpsUrl($input['official_url']), 422, 'Official URL must be a valid public HTTPS URL.');
            abort_unless($urlGuard->isLikelyOfficialHost($input['official_url']), 422, 'Competitor websites cannot be used as official verification sources.');
        }

        $discoveredNotice->update([
            'verification_status' => $input['verification_status'],
            'official_source_name' => $input['official_source_name'] ?? $discoveredNotice->official_source_name,
            'official_url' => $input['official_url'] ?? $discoveredNotice->official_url,
            'official_pdf_url' => $input['official_pdf_url'] ?? $discoveredNotice->official_pdf_url,
            'verification_method' => 'manual_admin',
            'verification_notes' => $input['verification_notes'],
            'verified_by' => $request->user()->id,
            'verified_at' => $input['verification_status'] === 'verified' ? now() : null,
        ]);

        DB::table('audit_logs')->insert([
            'id' => (string) Str::ulid(),
            'actor_id' => $request->user()->id,
            'action' => 'discovered_notice.verification_updated',
            'target_type' => 'discovered_notice',
            'target_id' => (string) $discoveredNotice->id,
            'after' => json_encode(['status' => $input['verification_status'], 'official_url' => $input['official_url'] ?? null]),
            'created_at' => now(),
        ]);

        return ['data' => $discoveredNotice->fresh()];
    }

    public function importDraft(Request $request, DiscoveredNotice $discoveredNotice, NoticeImportService $importer)
    {
        $content = $importer->importAsDraft($discoveredNotice, $request->user()->id);

        return response()->json(['data' => ['discovered_notice_id' => $discoveredNotice->id, 'content_id' => $content->id, 'status' => $content->status->value]], 201);
    }
}
