<?php

namespace Tests\Feature;

use App\Domain\Content\Content;
use App\Models\DiscoveredNotice;
use App\Models\NoticeFetchLog;
use App\Models\NoticeSource;
use App\Models\User;
use App\Services\Notices\NoticeDeduplicationService;
use App\Services\Notices\NoticeDiscoveryService;
use App\Services\Notices\NoticeImportService;
use App\Services\Notices\NoticeParserService;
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

    public function test_import_service_maps_cms_keys_and_repair_command_preserves_manual_edits(): void
    {
        $source = NoticeSource::create([
            'name' => 'SSC Official',
            'base_url' => 'https://ssc.gov.in/feed.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        $notice = DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'title' => 'SSC CGL 2026',
            'normalized_title' => 'ssc cgl 2026',
            'organization' => 'SSC',
            'category' => 'jobs',
            'summary' => 'Combined Graduate Level Examination.',
            'advertisement_number' => 'SSC/CGL/2026',
            'total_vacancies' => '5000',
            'qualification' => 'Bachelor Degree',
            'age_limit' => '18-30 years',
            'application_fee' => 'Rs. 100',
            'selection_process' => 'Tier I and Tier II',
            'application_start_date' => '2026-09-01',
            'application_closing_date' => '2026-09-30',
            'discovery_url' => 'https://ssc.gov.in/cgl-2026',
            'normalized_discovery_url' => 'https://ssc.gov.in/cgl-2026',
            'official_url' => 'https://ssc.gov.in/cgl-2026',
            'official_pdf_url' => 'https://ssc.gov.in/cgl-2026.pdf',
            'dedupe_hash' => hash('sha256', 'ssc-cgl-mapping-test'),
            'verification_status' => 'pending',
        ]);

        $content = app(NoticeImportService::class)->importAsDraft($notice);
        $this->assertSame('draft', $content->status->value);
        $this->assertSame('5000', $content->details['vacancies']);
        $this->assertStringContainsString('Bachelor Degree', $content->details['eligibility']);
        $this->assertStringContainsString('18-30 years', $content->details['eligibility']);
        $this->assertSame('Rs. 100', $content->details['fees']);
        $this->assertStringContainsString('2026-09-01', $content->details['important_dates']);
        $this->assertStringContainsString('2026-09-30', $content->details['important_dates']);
        $this->assertSame('Tier I and Tier II', $content->details['exam_details']);
        $this->assertArrayNotHasKey('advertisement_number', $content->details);
        $this->assertStringContainsString('SSC/CGL/2026', $content->body);

        // Simulate legacy mismatched draft with one manual edit.
        $content->update(['details' => ['total_vacancies' => '5000', 'fees' => 'Manual fee override']]);

        // Dry-run must not modify DB.
        $this->artisan('notices:repair-drafts')->assertSuccessful();
        $this->assertArrayHasKey('total_vacancies', $content->fresh()->details);

        // Apply mode must fill missing CMS keys, drop legacy keys, and preserve manual edit.
        $this->artisan('notices:repair-drafts', ['--apply' => true])->assertSuccessful();
        $repaired = $content->fresh()->details;
        $this->assertSame('5000', $repaired['vacancies']);
        $this->assertSame('Manual fee override', $repaired['fees']);
        $this->assertArrayNotHasKey('total_vacancies', $repaired);

        // Idempotent re-run must not alter data.
        $this->artisan('notices:repair-drafts', ['--apply' => true])->assertSuccessful();
        $this->assertSame($repaired, $content->fresh()->details);
    }

    public function test_notice_source_review_enforces_permissions_validation_and_eligibility(): void
    {
        $admin = $this->adminUser();
        $member = User::factory()->create();
        $source = NoticeSource::create([
            'name' => 'Review Test Source',
            'base_url' => 'https://upsc.gov.in/review-test',
            'source_type' => 'official_government',
            'fetch_method' => 'html',
            'is_active' => false,
            'permission_status' => 'pending',
            'robots_status' => 'unknown',
        ]);

        // Unauthorized user rejected.
        $this->actingAs($member)->getJson('/api/v1/admin/notice-sources')->assertForbidden();
        $this->actingAs($member)
            ->putJson("/api/v1/admin/notice-sources/{$source->id}", ['permission_status' => 'approved'])
            ->assertForbidden();

        // Invalid enum rejected.
        $this->actingAs($admin)
            ->putJson("/api/v1/admin/notice-sources/{$source->id}", ['permission_status' => 'invalid'])
            ->assertUnprocessable();

        // Only all three conditions together make a source eligible.
        $this->assertFalse($source->fresh()->isPermittedForFetch());
        $this->actingAs($admin)
            ->putJson("/api/v1/admin/notice-sources/{$source->id}", [
                'is_active' => true,
                'permission_status' => 'approved',
                'robots_status' => 'unknown',
            ])->assertOk();
        $this->assertFalse($source->fresh()->isPermittedForFetch());

        $this->actingAs($admin)
            ->putJson("/api/v1/admin/notice-sources/{$source->id}", ['robots_status' => 'allowed'])
            ->assertOk();
        $this->assertTrue($source->fresh()->isPermittedForFetch());
    }

    public function test_nta_notices_parser_extracts_li_nta_notice_and_preserves_other_sources(): void
    {
        $html = <<<'HTML'
        <html><body>
          <nav><a href="/notices/">Notices</a><a href="/exams/neet/">NEET (UG)</a></nav>
          <ul>
            <li class="nta-notice">18 Sep 2026 UGC-NET December 2026 registration is open <a href="https://ugcnet.nta.ac.in/">Portal</a></li>
            <li class="nta-notice">21 Sep 2026 Supreme Court Affidavit <a href="/Download/Notice/Notice_20260921194816.pdf">PDF</a></li>
            <li class="nta-notice">29 Aug 2026 CSIR-UGC NET June 2026 result declared <a href="https://csirnet.nta.ac.in/">Result</a></li>
          </ul>
        </body></html>
        HTML;

        $parser = app(NoticeParserService::class);
        $items = $parser->parse($html, 'html', 'admissions', 'NTA', 'https://www.nta.gov.in/notices/', ['parser' => 'nta_notices']);

        $this->assertCount(3, $items);
        $this->assertSame('https://ugcnet.nta.ac.in/', $items[0]['discovery_url']);
        $this->assertNull($items[0]['official_pdf_url']);
        $this->assertNull($items[0]['application_closing_date']);
        $this->assertSame('https://www.nta.gov.in/Download/Notice/Notice_20260921194816.pdf', $items[1]['official_pdf_url']);
        $this->assertSame('results', $items[2]['category']);
    }

    public function test_pdf_extractor_supports_conservative_english_and_hindi_fields(): void
    {
        $extractor = app(NoticePdfExtractor::class);

        $english = "Advt No: SSC/2026/01\nTotal Vacancies: 2,500\nAge Limit: 18-27 years\nApplication Fee: General Rs. 100, SC/ST Nil\nEducational Qualification: Bachelor Degree from a recognized university\n";
        $enFields = $extractor->extractFields($english);
        $this->assertSame('18-27 years', $enFields['age_limit']);
        $this->assertSame('General Rs. 100, SC/ST Nil', $enFields['application_fee']);
        $this->assertSame('Bachelor Degree from a recognized university', $enFields['qualification']);
        $this->assertNull($enFields['application_closing_date']);

        $hindi = "आयु सीमा: 21 से 35 वर्ष\nआवेदन शुल्क: सामान्य 150 रुपये, एससी/एसटी निशुल्क\nशैक्षणिक योग्यता: मान्यता प्राप्त विश्वविद्यालय से स्नातक\n";
        $hiFields = $extractor->extractFields($hindi);
        $this->assertSame('21 से 35 वर्ष', $hiFields['age_limit']);
        $this->assertSame('सामान्य 150 रुपये, एससी/एसटी निशुल्क', $hiFields['application_fee']);
        $this->assertSame('मान्यता प्राप्त विश्वविद्यालय से स्नातक', $hiFields['qualification']);

        $corrupted = 'random ocr noise 12345 99999';
        $badFields = $extractor->extractFields($corrupted);
        $this->assertNull($badFields['total_vacancies']);
        $this->assertNull($badFields['age_limit']);
        $this->assertNull($badFields['application_fee']);
        $this->assertNull($badFields['qualification']);
    }

    public function test_deduplication_hashes_normalized_url_without_title_when_adv_no_absent(): void
    {
        $dedupe = app(NoticeDeduplicationService::class);

        // Same URL with different titles must produce the same hash.
        $this->assertSame(
            $dedupe->hash('https://upsc.gov.in/notices/cse-2026', null, 'upsc cse 2026'),
            $dedupe->hash('https://upsc.gov.in/notices/cse-2026', null, 'upsc civil services exam 2026 updated')
        );

        // Different URLs with same title must produce different hashes.
        $this->assertNotSame(
            $dedupe->hash('https://upsc.gov.in/notices/cse-2026', null, 'upsc cse 2026'),
            $dedupe->hash('https://upsc.gov.in/notices/ese-2026', null, 'upsc cse 2026')
        );

        // Advertisement number deduplication still takes precedence across URLs.
        $this->assertSame(
            $dedupe->hash('https://source-a.example/notice-1', 'ADV/2026/09', 'title a'),
            $dedupe->hash('https://source-b.example/notice-2', 'adv/2026/09', 'title b')
        );
    }

    public function test_cross_source_discovery_deduplicates_same_normalized_url(): void
    {
        Http::fake([
            'https://upsc.gov.in/feed-a.json' => Http::response([
                'items' => [
                    [
                        'title' => 'UPSC CSE 2026 Notification',
                        'url' => 'https://upsc.gov.in/notices/cse-2026?utm_source=feedA',
                    ],
                ],
            ], 200),
            'https://ssc.gov.in/feed-b.json' => Http::response([
                'items' => [
                    [
                        'title' => 'UPSC Civil Services Exam 2026 Updated Title',
                        'url' => 'https://UPSC.GOV.IN/notices/cse-2026/?utm_medium=feedB',
                    ],
                ],
            ], 200),
        ]);

        $sourceA = NoticeSource::create([
            'name' => 'Source A',
            'base_url' => 'https://upsc.gov.in/feed-a.json',
            'source_type' => 'official_government',
            'fetch_method' => 'api',
            'is_active' => true,
            'robots_status' => 'allowed',
            'permission_status' => 'approved',
        ]);
        $sourceB = NoticeSource::create([
            'name' => 'Source B',
            'base_url' => 'https://ssc.gov.in/feed-b.json',
            'source_type' => 'official_government',
            'fetch_method' => 'api',
            'is_active' => true,
            'robots_status' => 'allowed',
            'permission_status' => 'approved',
        ]);

        $service = app(NoticeDiscoveryService::class);
        $first = $service->fetchSource($sourceA);
        $second = $service->fetchSource($sourceB);

        $this->assertSame(1, $first['items_created']);
        $this->assertSame(0, $first['duplicates_skipped']);
        $this->assertSame(0, $second['items_created']);
        $this->assertSame(1, $second['duplicates_skipped']);
        $this->assertDatabaseCount('discovered_notices', 1);
    }

    public function test_nta_parser_extracts_leading_publication_date_conservatively(): void
    {
        $html = <<<'HTML'
        <html><body><ul>
          <li class="nta-notice">18 Sep 2026 UGC-NET December 2026 <a href="https://ugcnet.nta.ac.in/">Portal</a></li>
          <li class="nta-notice">8 September 2026 NEET Notice <a href="https://neet.nta.nic.in/">Portal</a></li>
          <li class="nta-notice">Missing date notice <a href="https://nta.ac.in/no-date">Link</a></li>
          <li class="nta-notice">32 Sep 2026 Invalid date notice <a href="https://nta.ac.in/bad-date">Link</a></li>
        </ul></body></html>
        HTML;

        $parser = app(NoticeParserService::class);
        $items = $parser->parse($html, 'html', 'admissions', 'NTA', 'https://www.nta.gov.in/notices/', ['parser' => 'nta_notices']);

        $this->assertCount(4, $items);
        $this->assertSame('2026-09-18', $items[0]['verification_evidence']['source_publication_date']);
        $this->assertSame('2026-09-08', $items[1]['verification_evidence']['source_publication_date']);
        $this->assertNull($items[2]['verification_evidence']['source_publication_date']);
        $this->assertNull($items[3]['verification_evidence']['source_publication_date']);
        $this->assertNull($items[0]['application_closing_date']);
    }

    public function test_expired_discovered_notice_cannot_be_published_or_scheduled_even_without_expires_at(): void
    {
        $admin = $this->adminUser();
        $author = User::factory()->create();
        $source = NoticeSource::create([
            'name' => 'UPSC Expired Guard Source',
            'base_url' => 'https://upsc.gov.in/feed.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        $content = Content::create([
            'type' => 'jobs',
            'locale' => 'en',
            'slug' => 'expired-guard-job',
            'title' => 'Expired Guard Job',
            'summary' => 'Summary',
            'body' => 'Body content',
            'organization' => 'UPSC',
            'source_url' => 'https://upsc.gov.in/expired-job',
            'status' => 'approved',
            'author_id' => $author->id,
            'reviewer_id' => $admin->id,
            'verified_at' => now()->subHour(),
            'expires_at' => null,
        ]);

        $notice = DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'content_id' => $content->id,
            'title' => 'Expired Guard Job',
            'normalized_title' => 'expired guard job',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/expired-job',
            'normalized_discovery_url' => 'https://upsc.gov.in/expired-job',
            'dedupe_hash' => hash('sha256', 'expired-guard-job'),
            'verification_status' => 'verified',
            'official_url' => 'https://upsc.gov.in/expired-job',
            'verified_by' => $admin->id,
            'verified_at' => now()->subHour(),
            'verification_evidence' => ['is_expired' => true],
        ]);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/content/{$content->id}/transitions", ['action' => 'publish'])
            ->assertUnprocessable();

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/content/{$content->id}/transitions", [
                'action' => 'schedule',
                'published_at' => now()->addDay()->toIso8601String(),
            ])->assertUnprocessable();

        $this->assertSame('approved', $content->fresh()->status->value);

        // Non-expired verified notice CAN be published.
        $notice->update(['verification_evidence' => ['is_expired' => false]]);
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/content/{$content->id}/transitions", ['action' => 'publish'])
            ->assertOk();
        $this->assertSame('published', $content->fresh()->status->value);
    }

    public function test_scheduled_publishing_skips_discovered_notice_marked_expired(): void
    {
        $admin = $this->adminUser();
        $author = User::factory()->create();
        $source = NoticeSource::create([
            'name' => 'UPSC Scheduled Expired Source',
            'base_url' => 'https://upsc.gov.in/feed.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        $content = Content::create([
            'type' => 'jobs',
            'locale' => 'en',
            'slug' => 'scheduled-expired-notice',
            'title' => 'Scheduled Expired Notice',
            'summary' => 'Summary',
            'body' => 'Body content',
            'organization' => 'UPSC',
            'source_url' => 'https://upsc.gov.in/expired-scheduled',
            'status' => 'scheduled',
            'author_id' => $author->id,
            'reviewer_id' => $admin->id,
            'verified_at' => now()->subHour(),
            'published_at' => now()->subMinute(),
            'expires_at' => null,
        ]);

        DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'content_id' => $content->id,
            'title' => 'Scheduled Expired Notice',
            'normalized_title' => 'scheduled expired notice',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/expired-scheduled',
            'normalized_discovery_url' => 'https://upsc.gov.in/expired-scheduled',
            'dedupe_hash' => hash('sha256', 'scheduled-expired-notice'),
            'verification_status' => 'verified',
            'official_url' => 'https://upsc.gov.in/expired-scheduled',
            'verified_by' => $admin->id,
            'verified_at' => now()->subHour(),
            'verification_evidence' => ['is_expired' => true],
        ]);

        $this->artisan('content:publish-due')->assertSuccessful();
        $this->assertSame('scheduled', $content->fresh()->status->value);
    }

    public function test_rediscovery_updates_last_seen_at_and_preserves_existing_evidence(): void
    {
        Http::fake([
            'https://upsc.gov.in/rediscover.json' => Http::response([
                'items' => [
                    [
                        'title' => 'UPSC Rediscovery Test',
                        'url' => 'https://upsc.gov.in/notices/rediscover-1',
                    ],
                ],
            ], 200),
        ]);

        $source = NoticeSource::create([
            'name' => 'UPSC Rediscovery',
            'base_url' => 'https://upsc.gov.in/rediscover.json',
            'source_type' => 'official_government',
            'fetch_method' => 'api',
            'is_active' => true,
            'robots_status' => 'allowed',
            'permission_status' => 'approved',
        ]);

        $service = app(NoticeDiscoveryService::class);
        $first = $service->fetchSource($source);
        $this->assertSame(1, $first['items_created']);

        $notice = DiscoveredNotice::firstOrFail();
        $originalDiscoveredAt = $notice->discovered_at?->toIso8601String();
        $notice->update([
            'verification_evidence' => [
                'source_publication_date' => '2026-09-18',
                'is_expired' => false,
            ],
        ]);

        $this->travel(5)->minutes();
        $second = $service->fetchSource($source);
        $this->assertSame(0, $second['items_created']);
        $this->assertSame(1, $second['duplicates_skipped']);
        $this->assertDatabaseCount('discovered_notices', 1);

        $fresh = $notice->fresh();
        $this->assertSame($originalDiscoveredAt, $fresh->discovered_at?->toIso8601String());
        $this->assertSame('pending', $fresh->verification_status);
        $this->assertSame('2026-09-18', $fresh->verification_evidence['source_publication_date']);
        $this->assertFalse($fresh->verification_evidence['is_expired']);
        $this->assertNotEmpty($fresh->verification_evidence['last_seen_at']);
    }

    public function test_dry_run_and_failed_fetch_do_not_change_last_seen_at(): void
    {
        $knownLastSeen = '2026-09-18T10:00:00+00:00';
        $source = NoticeSource::create([
            'name' => 'UPSC DryRun/Fail Source',
            'base_url' => 'https://upsc.gov.in/dryrun-fail.json',
            'source_type' => 'official_government',
            'fetch_method' => 'api',
            'is_active' => true,
            'robots_status' => 'allowed',
            'permission_status' => 'approved',
        ]);
        $notice = DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'title' => 'UPSC DryRun Fail Notice',
            'normalized_title' => 'upsc dryrun fail notice',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/notices/df-1',
            'normalized_discovery_url' => 'https://upsc.gov.in/notices/df-1',
            'dedupe_hash' => hash('sha256', 'url:https://upsc.gov.in/notices/df-1'),
            'verification_status' => 'pending',
            'verification_evidence' => [
                'last_seen_at' => $knownLastSeen,
                'source_publication_date' => '2026-09-18',
            ],
            'discovered_at' => now()->subDay(),
        ]);
        $originalDiscoveredAt = $notice->discovered_at?->toIso8601String();

        $service = app(NoticeDiscoveryService::class);

        // 1. Dry run must not mutate last_seen_at or create duplicates.
        Http::fake([
            'https://upsc.gov.in/dryrun-fail.json' => Http::sequence()
                ->push(['items' => [['title' => 'UPSC DryRun Fail Notice', 'url' => 'https://upsc.gov.in/notices/df-1']]], 200)
                ->push('Server Error', 500),
        ]);
        $dryRun = $service->fetchSource($source, true);
        $this->assertSame('success', $dryRun['status']);
        $this->assertSame(1, $dryRun['duplicates_skipped']);
        $this->assertSame($knownLastSeen, $notice->fresh()->verification_evidence['last_seen_at']);
        $this->assertSame($originalDiscoveredAt, $notice->fresh()->discovered_at?->toIso8601String());
        $this->assertDatabaseCount('discovered_notices', 1);

        // 2. Failed fetch must not mutate last_seen_at or remove/expire the notice.
        $failed = $service->fetchSource($source->fresh(), false);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame($knownLastSeen, $notice->fresh()->verification_evidence['last_seen_at']);
        $this->assertSame('pending', $notice->fresh()->verification_status);
        $this->assertDatabaseCount('discovered_notices', 1);
        $this->assertNotNull($source->fresh()->last_error);
    }

    public function test_discovered_notices_index_exposes_only_verifier_id_and_name(): void
    {
        $admin = $this->adminUser();
        $source = NoticeSource::create([
            'name' => 'Verifier Test Source',
            'base_url' => 'https://upsc.gov.in/verifier.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'title' => 'Verified Notice With Reviewer',
            'normalized_title' => 'verified notice with reviewer',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/notices/v-1',
            'normalized_discovery_url' => 'https://upsc.gov.in/notices/v-1',
            'dedupe_hash' => hash('sha256', 'url:https://upsc.gov.in/notices/v-1'),
            'verification_status' => 'verified',
            'official_url' => 'https://upsc.gov.in/notices/v-1',
            'verified_by' => $admin->id,
            'verified_at' => now(),
            'discovered_at' => now(),
        ]);

        DiscoveredNotice::create([
            'notice_source_id' => $source->id,
            'title' => 'Pending Notice No Reviewer',
            'normalized_title' => 'pending notice no reviewer',
            'category' => 'jobs',
            'discovery_url' => 'https://upsc.gov.in/notices/v-2',
            'normalized_discovery_url' => 'https://upsc.gov.in/notices/v-2',
            'dedupe_hash' => hash('sha256', 'url:https://upsc.gov.in/notices/v-2'),
            'verification_status' => 'pending',
            'discovered_at' => now()->subMinute(),
        ]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/admin/discovered-notices')
            ->assertOk();

        $rows = $response->json('data');
        $this->assertCount(2, $rows);
        $this->assertSame($admin->id, $rows[0]['verifier']['id']);
        $this->assertSame($admin->name, $rows[0]['verifier']['name']);
        $this->assertArrayNotHasKey('email', $rows[0]['verifier']);
        $this->assertNull($rows[1]['verifier']);
    }

    public function test_notice_sources_index_includes_failed_fetches_count(): void
    {
        $admin = $this->adminUser();
        $failing = NoticeSource::create([
            'name' => 'Alpha Failing Source',
            'base_url' => 'https://upsc.gov.in/alpha.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);
        $clean = NoticeSource::create([
            'name' => 'Beta Clean Source',
            'base_url' => 'https://ssc.gov.in/beta.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        NoticeFetchLog::create(['notice_source_id' => $failing->id, 'status' => 'failed', 'started_at' => now()->subMinutes(10)]);
        NoticeFetchLog::create(['notice_source_id' => $failing->id, 'status' => 'failed', 'started_at' => now()->subMinutes(5)]);
        NoticeFetchLog::create(['notice_source_id' => $failing->id, 'status' => 'success', 'started_at' => now()]);
        NoticeFetchLog::create(['notice_source_id' => $clean->id, 'status' => 'success', 'started_at' => now()]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/admin/notice-sources')
            ->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame(2, $rows[$failing->id]['failed_fetches_count']);
        $this->assertSame(0, $rows[$clean->id]['failed_fetches_count']);
    }

    public function test_notice_sources_index_includes_failed_fetches_count(): void
    {
        $admin = $this->adminUser();
        $failing = NoticeSource::create([
            'name' => 'Alpha Failing Source',
            'base_url' => 'https://upsc.gov.in/alpha.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);
        $clean = NoticeSource::create([
            'name' => 'Beta Clean Source',
            'base_url' => 'https://ssc.gov.in/beta.xml',
            'source_type' => 'official_government',
            'fetch_method' => 'rss',
            'is_active' => false,
            'permission_status' => 'pending',
        ]);

        \App\Models\NoticeFetchLog::create(['notice_source_id' => $failing->id, 'status' => 'failed', 'started_at' => now()->subMinutes(10)]);
        \App\Models\NoticeFetchLog::create(['notice_source_id' => $failing->id, 'status' => 'failed', 'started_at' => now()->subMinutes(5)]);
        \App\Models\NoticeFetchLog::create(['notice_source_id' => $failing->id, 'status' => 'success', 'started_at' => now()]);
        \App\Models\NoticeFetchLog::create(['notice_source_id' => $clean->id, 'status' => 'success', 'started_at' => now()]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/admin/notice-sources')
            ->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame(2, $rows[$failing->id]['failed_fetches_count']);
        $this->assertSame(0, $rows[$clean->id]['failed_fetches_count']);
    }
}
