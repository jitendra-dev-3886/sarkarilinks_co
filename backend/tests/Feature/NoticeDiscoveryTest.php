<?php

namespace Tests\Feature;

use App\Domain\Content\Content;
use App\Models\DiscoveredNotice;
use App\Models\NoticeSource;
use App\Models\User;
use App\Services\Notices\NoticePdfExtractor;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NoticeDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        $this->seed(AccessControlSeeder::class);
        $user = User::factory()->create();
        $roleId = DB::table('roles')->where('name', 'administrator')->value('id');
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);

        return $user;
    }

    public function test_ssrf_and_disabled_sources_are_blocked(): void
    {
        $admin = $this->adminUser();
        $this->actingAs($admin)
            ->postJson('/api/v1/admin/notice-sources', [
                'name' => 'Internal Test',
                'base_url' => 'https://127.0.0.1/feed',
                'source_type' => 'official_government',
                'fetch_method' => 'rss',
            ])->assertUnprocessable();

        $source = NoticeSource::create([
            'name' => 'Disabled Source',
            'base_url' => 'https://upsc.gov.in/rss.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        $this->artisan('notices:fetch', ['--source' => $source->id])->assertSuccessful();
        $this->assertDatabaseCount('discovered_notices', 0);
    }

    public function test_rss_fetch_deduplicates_and_imports_strictly_as_draft(): void
    {
        Http::fake([
            'https://upsc.gov.in/*' => Http::response(
                '<?xml version="1.0"?><rss><channel><item><title>UPSC Civil Services Exam 2026 Result</title><link>https://upsc.gov.in/notices/cse-2026-result?utm_source=test</link><description>Official result notification.</description></item></channel></rss>',
                200,
                ['Content-Type' => 'application/rss+xml']
            ),
        ]);

        $source = NoticeSource::create([
            'name' => 'UPSC Official',
            'base_url' => 'https://upsc.gov.in/rss.xml',
            'source_type' => 'official_government',
            'category' => 'jobs',
            'fetch_method' => 'rss',
            'is_active' => true,
            'robots_status' => 'allowed',
            'permission_status' => 'approved',
        ]);

        $this->artisan('notices:fetch', ['--source' => $source->id])->assertSuccessful();
        $this->assertDatabaseCount('discovered_notices', 1);
        $notice = DiscoveredNotice::firstOrFail();
        $this->assertSame('results', $notice->category);
        $this->assertSame('pending', $notice->verification_status);

        // Re-fetching must not create duplicates.
        $this->artisan('notices:fetch', ['--source' => $source->id])->assertSuccessful();
        $this->assertDatabaseCount('discovered_notices', 1);

        // Import strictly as draft — never published or publicly visible.
        $this->artisan('notices:import')->assertSuccessful();
        $content = Content::firstOrFail();
        $this->assertSame('draft', $content->status->value);
        $this->assertNull($content->published_at);
        $this->getJson('/api/v1/content')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_verification_rejects_competitor_url_and_accepts_official_url(): void
    {
        $admin = $this->adminUser();
        $source = NoticeSource::create([
            'name' => 'Discovery Source',
            'base_url' => 'https://example.com/feed.json',
            'source_type' => 'competitor',
            'fetch_method' => 'api',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);
        $notice = DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'title' => 'SSC CGL 2026 Notification',
            'normalized_title' => 'ssc cgl 2026 notification',
            'category' => 'jobs',
            'discovery_url' => 'https://example.com/ssc-cgl-2026',
            'normalized_discovery_url' => 'https://example.com/ssc-cgl-2026',
            'dedupe_hash' => hash('sha256', 'test-ssc-cgl'),
            'verification_status' => 'pending',
        ]);

        // Competitor URL must be rejected for official verification.
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/discovered-notices/{$notice->id}/verify", [
                'verification_status' => 'verified',
                'official_url' => 'https://example.com/ssc-cgl-2026',
                'verification_notes' => 'Tried competitor link.',
            ])->assertUnprocessable();

        // Official .gov.in URL succeeds and records audit trail.
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/discovered-notices/{$notice->id}/verify", [
                'verification_status' => 'verified',
                'official_source_name' => 'SSC Official',
                'official_url' => 'https://ssc.gov.in/notices/cgl-2026',
                'verification_notes' => 'Verified against official SSC notification.',
            ])->assertOk();

        $this->assertSame('verified', $notice->fresh()->verification_status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'discovered_notice.verification_updated', 'target_id' => $notice->id]);
    }

    public function test_unverified_and_partially_verified_discovered_notices_cannot_be_approved_or_published(): void
    {
        $admin = $this->adminUser();
        $author = User::factory()->create();
        $source = NoticeSource::create([
            'name' => 'Test Official',
            'base_url' => 'https://upsc.gov.in/feed.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);
        $content = Content::create([
            'type' => 'jobs',
            'locale' => 'en',
            'slug' => 'unverified-test-job',
            'title' => 'Unverified Test Job',
            'summary' => 'Summary',
            'body' => 'Body content',
            'organization' => 'UPSC',
            'source_url' => 'https://upsc.gov.in/test',
            'status' => 'in_review',
            'author_id' => $author->id,
        ]);
        $notice = DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'content_id' => $content->id,
            'title' => 'Unverified Test Job',
            'normalized_title' => 'unverified test job',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/test',
            'normalized_discovery_url' => 'https://upsc.gov.in/test',
            'dedupe_hash' => hash('sha256', 'unverified-test-job'),
            'verification_status' => 'partially_verified',
            'official_url' => 'https://upsc.gov.in/test',
        ]);

        // Partially verified notice must be blocked from approval.
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/content/{$content->id}/transitions", ['action' => 'approve'])
            ->assertUnprocessable();

        $this->assertSame('in_review', $content->fresh()->status->value);
        $this->getJson('/api/v1/content')->assertOk()->assertJsonCount(0, 'data');

        // Also block non-admin / unauthorized user from verification endpoints.
        $member = User::factory()->create();
        $this->actingAs($member)
            ->postJson("/api/v1/admin/discovered-notices/{$notice->id}/verify", [
                'verification_status' => 'verified',
                'official_url' => 'https://upsc.gov.in/test',
                'verification_notes' => 'Unauthorized attempt.',
            ])->assertForbidden();
    }

    public function test_scheduled_publishing_revalidates_discovered_notice_verification(): void
    {
        $admin = $this->adminUser();
        $author = User::factory()->create();
        $source = NoticeSource::create([
            'name' => 'UPSC Scheduled Source',
            'base_url' => 'https://upsc.gov.in/feed.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        // 1. Partially verified discovered notice must NOT be published by scheduler.
        $blockedContent = Content::create([
            'type' => 'jobs',
            'locale' => 'en',
            'slug' => 'scheduled-unverified',
            'title' => 'Scheduled Unverified Notice',
            'summary' => 'Summary',
            'body' => 'Body content',
            'organization' => 'UPSC',
            'source_url' => 'https://upsc.gov.in/unverified',
            'status' => 'scheduled',
            'author_id' => $author->id,
            'reviewer_id' => $admin->id,
            'verified_at' => now()->subHour(),
            'published_at' => now()->subMinute(),
        ]);
        DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'content_id' => $blockedContent->id,
            'title' => 'Scheduled Unverified Notice',
            'normalized_title' => 'scheduled unverified notice',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/unverified',
            'normalized_discovery_url' => 'https://upsc.gov.in/unverified',
            'dedupe_hash' => hash('sha256', 'scheduled-unverified'),
            'verification_status' => 'partially_verified',
            'official_url' => 'https://upsc.gov.in/unverified',
        ]);

        // 2. Properly verified discovered notice CAN be published by scheduler.
        $verifiedContent = Content::create([
            'type' => 'jobs',
            'locale' => 'en',
            'slug' => 'scheduled-verified',
            'title' => 'Scheduled Verified Notice',
            'summary' => 'Summary',
            'body' => 'Body content',
            'organization' => 'UPSC',
            'source_url' => 'https://upsc.gov.in/verified',
            'status' => 'scheduled',
            'author_id' => $author->id,
            'reviewer_id' => $admin->id,
            'verified_at' => now()->subHour(),
            'published_at' => now()->subMinute(),
        ]);
        DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'content_id' => $verifiedContent->id,
            'title' => 'Scheduled Verified Notice',
            'normalized_title' => 'scheduled verified notice',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/verified',
            'normalized_discovery_url' => 'https://upsc.gov.in/verified',
            'dedupe_hash' => hash('sha256', 'scheduled-verified'),
            'verification_status' => 'verified',
            'official_url' => 'https://upsc.gov.in/verified',
            'verified_by' => $admin->id,
            'verified_at' => now()->subHour(),
        ]);

        // 3. Ordinary non-discovery scheduled content retains existing behavior.
        $manualContent = Content::create([
            'type' => 'jobs',
            'locale' => 'en',
            'slug' => 'scheduled-manual',
            'title' => 'Scheduled Manual Notice',
            'summary' => 'Summary',
            'body' => 'Body content',
            'organization' => 'UPSC',
            'source_url' => 'https://upsc.gov.in/manual',
            'status' => 'scheduled',
            'author_id' => $author->id,
            'reviewer_id' => $admin->id,
            'verified_at' => now()->subHour(),
            'published_at' => now()->subMinute(),
        ]);

        $this->artisan('content:publish-due')->assertSuccessful();

        $this->assertSame('scheduled', $blockedContent->fresh()->status->value);
        $this->assertSame('published', $verifiedContent->fresh()->status->value);
        $this->assertSame('published', $manualContent->fresh()->status->value);
    }

    public function test_bulk_government_source_directory_imports_disabled_and_is_idempotent(): void
    {
        $admin = $this->adminUser();

        // Pre-existing manual configuration must be preserved.
        $existing = NoticeSource::create([
            'name' => 'My Custom UPSC',
            'base_url' => 'https://upsc.gov.in/',
            'source_type' => 'official_government',
            'fetch_method' => 'html',
            'is_active' => true,
            'permission_status' => 'approved',
        ]);

        // Bulk import all directory sources.
        $first = $this->actingAs($admin)
            ->postJson('/api/v1/admin/notice-sources/directory/import', [])
            ->assertCreated();
        $this->assertGreaterThan(20, $first->json('data.imported'));
        $this->assertSame(1, $first->json('data.skipped'));

        // Existing manual source must remain untouched.
        $this->assertSame('My Custom UPSC', $existing->fresh()->name);
        $this->assertTrue($existing->fresh()->is_active);

        // Every newly imported source must start disabled & pending.
        $this->assertSame(
            0,
            NoticeSource::where('id', '!=', $existing->id)->where('is_active', true)->count()
        );

        // Re-running import must be idempotent (0 imported, all skipped).
        $second = $this->actingAs($admin)
            ->postJson('/api/v1/admin/notice-sources/directory/import', [])
            ->assertCreated();
        $this->assertSame(0, $second->json('data.imported'));
    }

    public function test_pdf_extractor_validates_safety_magic_bytes_size_and_expiry(): void
    {
        $extractor = app(NoticePdfExtractor::class);

        // Unsafe URL rejected.
        $unsafe = $extractor->downloadAndExtract('https://127.0.0.1/notice.pdf');
        $this->assertFalse($unsafe['ok']);

        // Invalid PDF (missing %PDF- magic bytes) rejected.
        Http::fake([
            'https://upsc.gov.in/fake.pdf' => Http::response('<html>not a pdf</html>', 200),
            'https://upsc.gov.in/huge.pdf' => Http::response('%PDF-'.str_repeat('A', NoticePdfExtractor::MAX_PDF_BYTES + 10), 200),
            'https://upsc.gov.in/valid.pdf' => Http::response("%PDF-1.4\nfake pdf bytes", 200),
        ]);

        $invalid = $extractor->downloadAndExtract('https://upsc.gov.in/fake.pdf');
        $this->assertFalse($invalid['ok']);

        $huge = $extractor->downloadAndExtract('https://upsc.gov.in/huge.pdf');
        $this->assertFalse($huge['ok']);

        $valid = $extractor->downloadAndExtract(
            'https://upsc.gov.in/valid.pdf',
            fn () => "Advt No: UPSC/2026/05\nTotal Vacancies: 1,250\nStart Date: 01/01/2025\nLast Date: 15/01/2025\n"
        );
        $this->assertTrue($valid['ok']);

        $fields = $extractor->extractFields((string) $valid['text']);
        $this->assertSame('UPSC/2026/05', $fields['advertisement_number']);
        $this->assertSame('1250', $fields['total_vacancies']);
        $this->assertSame('2025-01-01', $fields['application_start_date']);
        $this->assertSame('2025-01-15', $fields['application_closing_date']);
        $this->assertTrue($fields['is_expired']);
    }

    public function test_discovery_service_invokes_pdf_extractor_and_merges_fields_pending(): void
    {
        Http::fake([
            'https://upsc.gov.in/feed.json' => Http::response([
                'items' => [
                    [
                        'title' => 'UPSC Engineering Services Exam 2026',
                        'url' => 'https://upsc.gov.in/notices/ese-2026',
                        'pdf_url' => 'https://upsc.gov.in/notices/ese-2026.pdf',
                        'organization' => 'UPSC',
                    ],
                ],
            ], 200),
            'https://upsc.gov.in/notices/ese-2026.pdf' => Http::response("%PDF-1.4\nsynthetic", 200),
        ]);

        $mockExtractor = $this->mock(NoticePdfExtractor::class);
        $mockExtractor->shouldReceive('downloadAndExtract')
            ->once()
            ->with('https://upsc.gov.in/notices/ese-2026.pdf')
            ->andReturn(['ok' => true, 'text' => 'Advt No: ESE/2026/01', 'error' => null]);
        $mockExtractor->shouldReceive('extractFields')
            ->once()
            ->andReturn([
                'advertisement_number' => 'ESE/2026/01',
                'total_vacancies' => '320',
                'application_start_date' => '2026-09-01',
                'application_closing_date' => '2026-09-30',
                'is_expired' => false,
            ]);

        $source = NoticeSource::create([
            'name' => 'UPSC JSON',
            'base_url' => 'https://upsc.gov.in/feed.json',
            'source_type' => 'official_government',
            'fetch_method' => 'api',
            'is_active' => true,
            'robots_status' => 'allowed',
            'permission_status' => 'approved',
        ]);

        $this->artisan('notices:fetch', ['--source' => $source->id])->assertSuccessful();

        $notice = DiscoveredNotice::firstOrFail();
        $this->assertSame('pending', $notice->verification_status);
        $this->assertSame('ESE/2026/01', $notice->advertisement_number);
        $this->assertSame('320', $notice->total_vacancies);
        $this->assertSame('UPSC', $notice->organization);
        $this->assertTrue((bool) ($notice->verification_evidence['pdf_extracted'] ?? false));
    }
}
