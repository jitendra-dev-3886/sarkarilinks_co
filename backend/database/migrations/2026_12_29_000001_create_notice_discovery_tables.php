<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notice_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('base_url', 2048);
            $table->string('source_type', 40)->default('official_government'); // official_government, competitor, rss, api, html
            $table->string('category', 60)->nullable();
            $table->string('fetch_method', 20)->default('rss'); // rss, api, html
            $table->unsignedInteger('fetch_interval')->default(360); // minutes
            $table->unsignedTinyInteger('priority')->default(5);
            $table->boolean('is_active')->default(false);
            $table->string('robots_status', 40)->default('unknown'); // allowed, disallowed, unknown
            $table->string('permission_status', 40)->default('pending'); // approved, pending, denied
            $table->timestamp('last_fetched_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('configuration')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'source_type']);
        });

        Schema::create('discovered_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_source_id')->constrained('notice_sources')->cascadeOnDelete();
            $table->foreignId('content_id')->nullable()->constrained('contents')->nullOnDelete();
            $table->string('title', 500);
            $table->string('normalized_title', 500);
            $table->string('organization', 255)->nullable();
            $table->string('department', 255)->nullable();
            $table->string('category', 60)->default('jobs');
            $table->text('summary')->nullable();
            $table->string('advertisement_number', 120)->nullable();
            $table->string('total_vacancies', 80)->nullable();
            $table->string('qualification', 500)->nullable();
            $table->string('age_limit', 255)->nullable();
            $table->string('application_fee', 255)->nullable();
            $table->text('selection_process')->nullable();
            $table->date('application_start_date')->nullable();
            $table->date('application_closing_date')->nullable();
            $table->date('exam_date')->nullable();
            $table->date('result_date')->nullable();
            $table->date('admit_card_date')->nullable();
            $table->string('discovery_url', 2048);
            $table->string('normalized_discovery_url', 2048);
            $table->string('official_source_name', 255)->nullable();
            $table->string('official_url', 2048)->nullable();
            $table->string('official_pdf_url', 2048)->nullable();
            $table->string('official_application_url', 2048)->nullable();
            $table->string('location', 255)->nullable();
            $table->text('important_instructions')->nullable();
            $table->string('dedupe_hash', 64)->unique();
            $table->foreignId('possible_duplicate_of_id')->nullable()->constrained('discovered_notices')->nullOnDelete();
            $table->string('verification_status', 30)->default('pending'); // pending, verified, partially_verified, not_verified, rejected
            $table->string('verification_method', 40)->nullable();
            $table->json('verification_evidence')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_notes')->nullable();
            $table->json('missing_fields')->nullable();
            $table->timestamp('discovered_at')->nullable();
            $table->timestamps();
            $table->index(['verification_status', 'category']);
            $table->index(['advertisement_number', 'organization']);
        });

        Schema::create('notice_fetch_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_source_id')->constrained('notice_sources')->cascadeOnDelete();
            $table->string('status', 30); // started, success, failed, skipped
            $table->unsignedInteger('items_found')->default(0);
            $table->unsignedInteger('items_created')->default(0);
            $table->unsignedInteger('duplicates_skipped')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['notice_source_id', 'status']);
        });

        // Add notice discovery & verification permissions following existing RBAC convention.
        foreach (['sources.manage', 'notices.verify'] as $perm) {
            DB::table('permissions')->insertOrIgnore(['name' => $perm]);
            $permissionId = DB::table('permissions')->where('name', $perm)->value('id');
            foreach (DB::table('roles')->whereIn('name', ['administrator', 'reviewer'])->get() as $role) {
                if ($role->name === 'administrator' || $perm === 'notices.verify') {
                    DB::table('permission_role')->insertOrIgnore([
                        'role_id' => $role->id,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_fetch_logs');
        Schema::dropIfExists('discovered_notices');
        Schema::dropIfExists('notice_sources');
    }
};
