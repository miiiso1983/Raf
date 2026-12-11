<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 5: budgets (REQ-CMP-002/003), approval engine (REQ-APR-*), product catalog (REQ-PRD-*), imports (REQ-TSK-003), KPI summaries (REQ-RPT-*). */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Catalog -------------------------------------------------------------------------------
        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('name', 150);
            $t->string('logo_path')->nullable();
            $t->string('status', 20)->default('active');
            $t->timestamps();
            $t->unique(['organization_id', 'name']);
        });

        Schema::create('product_categories', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('product_categories')->restrictOnDelete();
            $t->string('name', 150);
            $t->timestamps();
            $t->unique(['organization_id', 'name']);
        });

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('brand_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('category_id')->nullable()->constrained('product_categories')->restrictOnDelete();
            $t->string('sku', 80);
            $t->string('barcode', 32)->nullable();
            $t->string('name', 200);
            $t->string('packaging', 120)->nullable();
            $t->string('unit_of_measure', 30)->nullable();
            $t->unsignedBigInteger('reference_price_iqd')->nullable();
            $t->text('display_instructions')->nullable();
            $t->text('storage_instructions')->nullable();
            $t->string('image_path')->nullable();
            $t->string('planogram_path')->nullable();
            $t->string('status', 20)->default('active');
            $t->timestamps();
            $t->unique(['organization_id', 'sku']);
            $t->index(['organization_id', 'barcode']);
        });

        Schema::table('tasks', function (Blueprint $t) {
            $t->foreignId('brand_id')->nullable()->after('campaign_id')->constrained()->restrictOnDelete();
        });

        Schema::create('task_products', function (Blueprint $t) {
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->primary(['task_id', 'product_id']);
        });

        Schema::create('api_keys', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->string('prefix', 16)->unique();
            $t->char('secret_hash', 64);
            $t->json('scopes');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });

        // ---- Budgets --------------------------------------------------------------------------------
        Schema::create('budgets', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('name', 150);
            $t->string('scope_type', 20);          // organization, branch, region, brand, campaign
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedBigInteger('allocated_iqd');
            $t->string('enforcement', 10)->default('block'); // block | warn
            $t->string('status', 20)->default('active');     // active, closed
            $t->unsignedInteger('lock_version')->default(0);
            $t->foreignId('created_by_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->timestamps();
            $t->index(['organization_id', 'status', 'scope_type', 'scope_id']);
        });

        Schema::create('budget_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('budget_id')->constrained()->restrictOnDelete();
            $t->string('bucket_from', 10)->nullable();    // NULL, reserved, approved
            $t->string('bucket_to', 10);                  // reserved, approved, paid, released
            $t->bigInteger('amount_iqd');
            $t->string('source_type', 20);                // assignment, receivable, adjustment
            $t->unsignedBigInteger('source_id');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['budget_id', 'source_type', 'source_id', 'bucket_to'], 'budget_entry_once');
        });

        // ---- Approvals ------------------------------------------------------------------------------
        Schema::create('approval_workflows', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('name', 150);
            $t->string('subject_type', 20)->default('task');
            $t->boolean('is_enabled')->default(true);
            $t->unsignedSmallInteger('priority')->default(100);  // lower runs first
            $t->json('conditions')->nullable();   // {min_amount_iqd, branch_ids[], campaign_only, service_type_ids[]}
            $t->foreignId('created_by_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->timestamps();
            $t->index(['organization_id', 'subject_type', 'is_enabled']);
        });

        Schema::create('approval_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workflow_id')->constrained('approval_workflows')->cascadeOnDelete();
            $t->unsignedTinyInteger('sequence');
            $t->string('mode', 5)->default('any');          // any | all (parallel)
            $t->json('approver_rule');                       // {role, scope: organization|branch} or {membership_ids: []}
            $t->unsignedBigInteger('min_amount_iqd')->nullable();
            $t->unsignedSmallInteger('expiry_hours')->default(24);
            $t->json('escalate_to_rule')->nullable();
            $t->unique(['workflow_id', 'sequence']);
        });

        Schema::create('approval_requests', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('subject_type', 20);
            $t->unsignedBigInteger('subject_id');
            $t->unsignedInteger('subject_version');
            $t->foreignId('workflow_id')->constrained('approval_workflows')->restrictOnDelete();
            $t->string('status', 20)->default('pending');   // pending, approved, rejected, returned, withdrawn, expired
            $t->unsignedBigInteger('amount_iqd');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->foreignId('requested_by_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->unsignedTinyInteger('current_step')->nullable();
            $t->json('step_approvers')->nullable();         // membership ids eligible at the current step
            $t->timestamp('step_due_at')->nullable();
            $t->timestamp('escalated_at')->nullable();
            $t->string('reason', 500)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->string('open_key', 60)->nullable()->storedAs("IF(status = 'pending', CONCAT(subject_type, '-', subject_id), NULL)");
            $t->unique('open_key');
            $t->index(['subject_type', 'subject_id']);
            $t->index(['organization_id', 'status']);
        });

        Schema::create('approval_decisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('approval_request_id')->constrained()->restrictOnDelete();
            $t->unsignedTinyInteger('step_sequence');
            $t->unsignedBigInteger('membership_id')->nullable();          // NULL for system (expiry/escalation)
            $t->unsignedBigInteger('on_behalf_of_membership_id')->nullable();
            $t->string('decision', 20);   // approve, reject, return, escalated, expired, withdrawn
            $t->string('reason', 500)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->string('vote_key', 60)->nullable()->storedAs("IF(decision = 'approve', CONCAT(approval_request_id, '-', step_sequence, '-', COALESCE(on_behalf_of_membership_id, membership_id)), NULL)");
            $t->unique('vote_key');
        });

        Schema::create('delegations', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('from_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->foreignId('to_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['to_membership_id', 'starts_at', 'ends_at']);
        });

        // ---- Imports --------------------------------------------------------------------------------
        Schema::create('import_jobs', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('kind', 20);             // tasks, products
            $t->boolean('dry_run');
            $t->string('status', 20);           // valid, invalid, imported
            $t->string('filename', 200);
            $t->char('file_hash', 64);
            $t->unsignedInteger('total_rows');
            $t->unsignedInteger('error_rows');
            $t->json('errors');
            $t->json('result')->nullable();
            $t->foreignId('created_by_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->timestamps();
            $t->index(['organization_id', 'created_at']);
        });

        // ---- Reporting summaries (REQ-RPT-002) ------------------------------------------------------
        Schema::create('kpi_daily', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('governorate_id');
            $t->unsignedBigInteger('branch_id')->default(0);
            $t->unsignedBigInteger('campaign_id')->default(0);
            $t->unsignedBigInteger('brand_id')->default(0);
            $t->unsignedBigInteger('service_type_id');
            $t->unsignedInteger('slots_posted')->default(0);
            $t->unsignedInteger('slots_filled')->default(0);
            $t->unsignedBigInteger('fill_minutes_sum')->default(0);
            $t->unsignedInteger('slots_completed')->default(0);
            $t->unsignedInteger('slots_no_show')->default(0);
            $t->unsignedInteger('slots_cancelled')->default(0);
            $t->unsignedBigInteger('gmv_iqd')->default(0);
            $t->unsignedBigInteger('commission_iqd')->default(0);
            $t->unsignedInteger('disputes')->default(0);
            $t->timestamp('refreshed_at');
            $t->unique(['day', 'organization_id', 'governorate_id', 'branch_id', 'campaign_id', 'brand_id', 'service_type_id'], 'kpi_daily_dims');
            $t->index(['organization_id', 'day']);
        });

        DB::statement('ALTER TABLE campaigns ADD COLUMN description TEXT NULL AFTER name, ADD COLUMN brand_id BIGINT UNSIGNED NULL AFTER description, ADD COLUMN kpi_targets JSON NULL AFTER brand_id');
    }

    public function down(): void
    {
        Schema::table('campaigns', fn (Blueprint $t) => $t->dropColumn(['description', 'brand_id', 'kpi_targets']));
        foreach (['kpi_daily', 'import_jobs', 'delegations', 'approval_decisions', 'approval_requests', 'approval_steps', 'approval_workflows', 'budget_entries', 'budgets', 'api_keys', 'task_products'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('tasks', function (Blueprint $t) {
            $t->dropConstrainedForeignId('brand_id');
        });
        foreach (['products', 'product_categories', 'brands'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
