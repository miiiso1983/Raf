<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 — Trust: mutual ratings (REQ-RAT-*), reliability events (REQ-RAT-003), level history (REQ-ACD-004),
 * Dispute Center (REQ-DSP-*) on the Phase 4 `disputes` table, Risk Center cases (REQ-RSK-*).
 * Append-only tables (📜 in DATABASE_ERD): reliability_events, dispute_events, risk_case_notes, worker_level_history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ratings', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_slot_id')->constrained();
            $t->foreignId('assignment_id')->constrained();
            $t->foreignId('organization_id')->constrained();
            $t->foreignId('worker_profile_id')->constrained();
            $t->string('rater_type', 12);                    // requester (rates the worker), worker (rates the organization)
            $t->foreignId('rater_user_id')->constrained('users');
            $t->json('scores');                              // criterion => 1..5
            $t->decimal('overall', 3, 2);
            $t->string('comment', 1000)->nullable();
            $t->timestamp('submitted_at');
            $t->timestamp('revealed_at')->nullable();
            $t->timestamp('hidden_at')->nullable();          // set only by an upheld rating appeal
            $t->foreignId('hidden_by_dispute_id')->nullable();
            $t->unique(['assignment_id', 'rater_type']);
            $t->index(['worker_profile_id', 'rater_type', 'revealed_at']);
            $t->index(['organization_id', 'rater_type', 'revealed_at']);
        });

        Schema::table('organizations', function (Blueprint $t) {
            $t->decimal('rating_avg', 3, 2)->nullable();
            $t->unsignedInteger('rating_count')->default(0);
            $t->boolean('show_in_worker_passport')->default(false);   // REQ-PSP-001: company names hidden unless the company consents
        });

        Schema::create('reliability_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('worker_profile_id')->constrained();
            $t->string('kind', 40);
            $t->decimal('weight', 4, 2);
            $t->string('source_type', 30);
            $t->unsignedBigInteger('source_id');
            $t->timestamp('occurred_at');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['kind', 'source_type', 'source_id']);
            $t->index(['worker_profile_id', 'occurred_at']);
        });
        // Exclusions are separate rows so events stay append-only (a dispute decision can exclude an event).
        Schema::create('reliability_exclusions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('reliability_event_id')->unique()->constrained();
            $t->foreignId('dispute_id')->nullable();
            $t->string('reason', 500);
            $t->foreignId('actor_user_id')->constrained('users');
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('worker_level_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('worker_profile_id')->constrained();
            $t->string('from_level', 20);
            $t->string('to_level', 20);
            $t->json('facts');
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::table('worker_profiles', function (Blueprint $t) {
            $t->timestamp('reliability_refreshed_at')->nullable();
            $t->boolean('gamification_enabled')->default(true);   // REQ-PSP-002: optional
        });

        // ---- Dispute Center (extends the Phase 4 table) ----
        Schema::table('disputes', function (Blueprint $t) {
            $t->foreignId('organization_id')->nullable()->after('type')->constrained();
            $t->foreignId('worker_profile_id')->nullable()->after('organization_id')->constrained();
            $t->foreignId('assignment_id')->nullable()->after('task_slot_id')->constrained();
            $t->foreignId('rating_id')->nullable()->after('receivable_id')->constrained();
            $t->string('opened_by_side', 12)->default('worker')->after('opened_by_user_id');   // worker, requester, staff
            $t->foreignId('assigned_to_user_id')->nullable()->constrained('users');
            $t->string('outcome', 20)->nullable();            // upheld, partially_upheld, rejected
            $t->timestamp('enforced_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('appeal_until')->nullable();
            $t->foreignId('appeal_of_id')->nullable()->unique()->constrained('disputes');
            $t->index(['status', 'assigned_to_user_id']);
        });
        // One open dispute per receivable stays true for the whole open life (open, awaiting_parties, under_review).
        DB::statement('ALTER TABLE disputes DROP INDEX dispute_one_open_per_receivable, DROP COLUMN open_key');
        DB::statement("ALTER TABLE disputes ADD COLUMN open_key BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status IN ('open', 'awaiting_parties', 'under_review'), receivable_id, NULL)) STORED, ADD UNIQUE KEY dispute_one_open_per_receivable (open_key)");
        DB::statement("ALTER TABLE disputes ADD COLUMN open_slot_key VARCHAR(80) GENERATED ALWAYS AS (IF(status IN ('open', 'awaiting_parties', 'under_review') AND receivable_id IS NULL AND appeal_of_id IS NULL, CONCAT(type, ':', COALESCE(assignment_id, 0), ':', COALESCE(rating_id, 0), ':', opened_by_side), NULL)) STORED, ADD UNIQUE KEY dispute_one_open_per_subject (open_slot_key)");

        Schema::create('dispute_events', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('dispute_id')->constrained();
            $t->string('kind', 30);   // message, evidence, clarification_request, assigned, status, decision, enforcement, internal_note
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->string('actor_side', 12);                     // worker, requester, staff, system
            $t->string('visible_to', 12)->default('all');     // all, staff, worker, requester
            $t->text('body')->nullable();
            $t->json('data')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_mime', 80)->nullable();
            $t->char('file_sha256', 64)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['dispute_id', 'id']);
        });

        // ---- Risk Center ----
        Schema::table('risk_signals', function (Blueprint $t) {
            $t->string('status', 12)->default('open');   // open, linked, dismissed
            $t->unsignedBigInteger('risk_case_id')->nullable();
            $t->string('dedup_key', 120)->nullable()->unique();
            $t->index(['status', 'kind']);
        });
        Schema::create('risk_cases', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('subject_type', 20);       // user, worker, organization
            $t->unsignedBigInteger('subject_id');
            $t->string('title', 200);
            $t->string('severity', 10);
            $t->string('status', 20)->default('open');   // open, investigating, confirmed, closed
            $t->foreignId('assigned_to_user_id')->nullable()->constrained('users');
            $t->string('outcome', 30)->nullable();       // no_action, warning, temporary_restriction, referred
            $t->timestamp('restricted_until')->nullable();
            $t->foreignId('opened_by_user_id')->nullable()->constrained('users');
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'severity']);
            $t->index(['subject_type', 'subject_id']);
        });
        Schema::create('risk_case_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('risk_case_id')->constrained();
            $t->foreignId('actor_user_id')->constrained('users');
            $t->string('kind', 20)->default('note');   // note, status, assignment, outcome
            $t->text('body');
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('restricted_until')->nullable();   // temporary restriction from a confirmed risk case only
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('restricted_until'));
        Schema::dropIfExists('risk_case_notes');
        Schema::dropIfExists('risk_cases');
        Schema::table('risk_signals', function (Blueprint $t) {
            $t->dropUnique(['dedup_key']);
            $t->dropIndex(['status', 'kind']);
            $t->dropColumn(['status', 'risk_case_id', 'dedup_key']);
        });
        Schema::dropIfExists('dispute_events');
        DB::statement('ALTER TABLE disputes DROP INDEX dispute_one_open_per_subject, DROP COLUMN open_slot_key');
        Schema::table('disputes', function (Blueprint $t) {
            $t->dropConstrainedForeignId('appeal_of_id');
            $t->dropConstrainedForeignId('rating_id');
            $t->dropConstrainedForeignId('assignment_id');
            $t->dropConstrainedForeignId('worker_profile_id');
            $t->dropConstrainedForeignId('organization_id');
            $t->dropConstrainedForeignId('assigned_to_user_id');
            $t->dropColumn(['opened_by_side', 'outcome', 'enforced_at', 'closed_at', 'appeal_until']);
        });
        Schema::table('worker_profiles', fn (Blueprint $t) => $t->dropColumn(['reliability_refreshed_at', 'gamification_enabled']));
        Schema::dropIfExists('worker_level_history');
        Schema::dropIfExists('reliability_exclusions');
        Schema::dropIfExists('reliability_events');
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn(['rating_avg', 'rating_count', 'show_in_worker_passport']));
        Schema::dropIfExists('ratings');
    }
};
