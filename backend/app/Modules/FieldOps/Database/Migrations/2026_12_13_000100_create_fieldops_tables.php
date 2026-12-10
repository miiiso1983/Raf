<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 — field operations (DATABASE_ERD §6–8): SOP/forms, attendance, evidence, review, extensions, cancellations,
 * and the append-only state transition log. Execution and review state live on task_slots (TASK_LIFECYCLE §3–4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sop_templates', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->nullable()->constrained();   // NULL = platform library
            $t->string('key', 60);
            $t->json('name');
            $t->foreignId('service_type_id')->nullable()->constrained();
            $t->string('status', 20)->default('active');
            $t->unsignedBigInteger('latest_version_id')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'key']);
        });
        Schema::create('sop_versions', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('sop_template_id')->constrained();
            $t->unsignedInteger('version');
            $t->json('schema');
            $t->string('status', 20)->default('draft');   // draft, published, retired
            $t->char('schema_hash', 64)->nullable();
            $t->timestamp('published_at')->nullable();
            $t->foreignId('published_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['sop_template_id', 'version']);
        });
        Schema::table('tasks', function (Blueprint $t) {
            $t->foreignId('sop_version_id')->nullable()->after('photo_requirements')->constrained('sop_versions');
            $t->boolean('requires_site_approval')->default(false)->after('sop_version_id');
            $t->unsignedSmallInteger('geofence_radius_m')->nullable()->after('requires_site_approval');
        });
        Schema::table('task_slots', function (Blueprint $t) {
            // execution_status grows: booked → arrived → start_approval_pending → in_progress → submitted; no_show, interrupted.
            $t->string('review_status', 40)->default('not_submitted')->after('execution_status');
            $t->unsignedInteger('review_version')->default(0)->after('review_status');
            $t->unsignedTinyInteger('correction_rounds')->default(0)->after('review_version');
            $t->boolean('dispute_open')->default(false)->after('correction_rounds');
            $t->boolean('risk_hold')->default(false)->after('dispute_open');
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('review_due_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->string('approved_by_type', 10)->nullable();   // user, system
            $t->index(['review_status', 'review_due_at']);
        });
        Schema::table('assignments', function (Blueprint $t) {
            $t->foreignId('sop_version_id')->nullable()->after('worker_profile_id')->constrained('sop_versions');   // frozen at booking (REQ-SOP-004)
            $t->timestamp('arrived_at')->nullable();
            $t->timestamp('site_approved_at')->nullable();
            $t->timestamp('work_started_at')->nullable();
            $t->timestamp('work_ended_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
        });

        Schema::create('task_state_transitions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained();
            $t->foreignId('task_slot_id')->nullable()->constrained();
            $t->foreignId('assignment_id')->nullable()->constrained();
            $t->string('dimension', 20);   // posting, execution, review
            $t->string('from_state', 40)->nullable();
            $t->string('to_state', 40);
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->string('actor_type', 20);   // worker, requester, system, platform
            $t->string('reason_code', 60)->nullable();
            $t->text('note')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['task_slot_id', 'created_at']);
        });

        Schema::create('attendance_events', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_slot_id')->constrained();
            $t->foreignId('assignment_id')->constrained();
            $t->string('kind', 20);   // check_in, site_approval, work_start, check_out
            $t->string('method', 20);   // gps, qr, otp, supervisor
            $t->geometry('location', subtype: 'point', srid: 4326)->nullable();
            $t->unsignedInteger('accuracy_m')->nullable();
            $t->unsignedInteger('distance_m')->nullable();
            $t->boolean('within_geofence')->nullable();
            $t->timestamp('device_time')->nullable();
            $t->timestamp('server_time')->useCurrent();
            $t->boolean('mock_location')->default(false);
            $t->json('signals')->nullable();
            $t->foreignId('approved_by_user_id')->nullable()->constrained('users');
            $t->string('exception_reason', 500)->nullable();
            $t->uuid('client_uuid');
            $t->boolean('provisional')->default(false);
            $t->unique(['assignment_id', 'client_uuid']);
            $t->index(['task_slot_id', 'kind']);
        });

        Schema::create('task_evidence', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_slot_id')->constrained();
            $t->foreignId('assignment_id')->constrained();
            $t->string('form_field_key', 60)->nullable();
            $t->string('category', 20);   // before, after, other, form
            $t->string('disk', 20);
            $t->string('storage_path');
            $t->string('mime', 60);
            $t->unsignedInteger('bytes');
            $t->unsignedSmallInteger('width')->nullable();
            $t->unsignedSmallInteger('height')->nullable();
            $t->char('sha256', 64)->index();
            $t->char('phash', 16)->nullable()->index();   // 64-bit difference hash, hex
            $t->timestamp('captured_at_device')->nullable();
            $t->timestamp('received_at')->useCurrent();
            $t->geometry('location', subtype: 'point', srid: 4326)->nullable();
            $t->unsignedInteger('accuracy_m')->nullable();
            $t->uuid('client_uuid');
            $t->unsignedBigInteger('superseded_by_id')->nullable();
            $t->unique(['assignment_id', 'client_uuid']);
        });

        Schema::create('form_responses', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_slot_id')->constrained();
            $t->foreignId('assignment_id')->constrained();
            $t->foreignId('sop_version_id')->constrained('sop_versions');
            $t->json('answers');
            $t->string('status', 20)->default('draft');   // draft, submitted, superseded
            $t->unsignedTinyInteger('round')->default(0);
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
            $t->index(['assignment_id', 'status']);
        });
        Schema::create('form_alerts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('form_response_id')->constrained();
            $t->string('rule_key', 60);
            $t->string('severity', 10);
            $t->json('data')->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('review_actions', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_slot_id')->constrained();
            $t->foreignId('assignment_id')->constrained();
            $t->string('action', 30);   // approve, request_correction, reject, auto_approve
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->string('reason_code', 60)->nullable();
            $t->text('note')->nullable();
            $t->json('items')->nullable();
            $t->unsignedTinyInteger('round')->default(0);
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('extension_requests', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('assignment_id')->constrained();
            $t->unsignedInteger('original_minutes');
            $t->unsignedInteger('additional_minutes');
            $t->unsignedBigInteger('original_pay_iqd');
            $t->unsignedBigInteger('additional_pay_iqd');
            $t->unsignedBigInteger('new_total_iqd');
            $t->string('requested_by_type', 10);   // requester, worker
            $t->foreignId('requested_by_user_id')->constrained('users');
            $t->string('status', 20)->default('pending');   // pending, accepted, declined, expired, withdrawn
            $t->timestamp('worker_decided_at')->nullable();
            $t->foreignId('requester_decided_by')->nullable()->constrained('users');
            $t->timestamp('requester_decided_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        DB::statement("ALTER TABLE extension_requests ADD COLUMN pending_key BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status = 'pending', assignment_id, NULL)) STORED, ADD UNIQUE KEY extension_one_pending (pending_key)");

        Schema::create('cancellations', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('assignment_id')->unique()->constrained();
            $t->string('cancelled_by_type', 10);   // worker, requester, platform
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->string('timing_bucket', 20);   // early, late, very_late, after_arrival
            $t->unsignedInteger('notice_minutes');
            $t->string('reason', 500)->nullable();
            $t->json('policy_snapshot');
            $t->string('reliability_effect', 10)->nullable();   // none, minor, major (worker)
            $t->unsignedTinyInteger('compensation_pct')->nullable();   // requester, informational — RafGo moves no money
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('risk_signals', function (Blueprint $t) {
            $t->id();
            $t->string('subject_type', 30);
            $t->unsignedBigInteger('subject_id');
            $t->string('kind', 40);   // gps_outside_geofence, low_accuracy, mock_location, duplicate_photo, similar_photo
            $t->string('severity', 10);
            $t->json('data')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['risk_signals', 'cancellations', 'extension_requests', 'review_actions', 'form_alerts', 'form_responses', 'task_evidence', 'attendance_events', 'task_state_transitions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('assignments', fn (Blueprint $t) => $t->dropConstrainedForeignId('sop_version_id'));
        Schema::table('assignments', fn (Blueprint $t) => $t->dropColumn(['arrived_at', 'site_approved_at', 'work_started_at', 'work_ended_at', 'submitted_at']));
        Schema::table('task_slots', fn (Blueprint $t) => $t->dropColumn(['review_status', 'review_version', 'correction_rounds', 'dispute_open', 'risk_hold', 'submitted_at', 'review_due_at', 'approved_at', 'approved_by_type']));
        Schema::table('tasks', function (Blueprint $t) {
            $t->dropConstrainedForeignId('sop_version_id');
            $t->dropColumn(['requires_site_approval', 'geofence_radius_m']);
        });
        Schema::dropIfExists('sop_versions');
        Schema::dropIfExists('sop_templates');
    }
};
