<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Task engine, booking and matching (DATABASE_ERD §5, TASK_LIFECYCLE §2–3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_types', function (Blueprint $t) {
            $t->id();
            $t->string('key', 60)->unique();
            $t->json('name');
        });

        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('name', 200);
            $t->date('start_date');
            $t->date('end_date');
            $t->string('status', 20)->default('active');
            $t->foreignId('created_by_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->timestamps();
            $t->index(['organization_id', 'status']);
        });

        Schema::create('recurring_schedules', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->json('template');                     // task fields applied to each occurrence
            $t->json('weekdays');                     // ISO weekdays 1..7 (Mon..Sun)
            $t->time('start_time');
            $t->time('end_time');
            $t->date('start_date');
            $t->date('end_date');
            $t->string('timezone', 40)->default('Asia/Baghdad');
            $t->date('last_generated_until')->nullable();
            $t->string('status', 20)->default('active');  // active, ended, cancelled
            $t->boolean('auto_publish')->default(false);
            $t->foreignId('created_by_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->timestamps();
        });

        Schema::create('routes', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->timestamps();
        });

        Schema::create('route_stops', function (Blueprint $t) {
            $t->id();
            $t->foreignId('route_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('sequence');
            $t->foreignId('retail_location_id')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('planned_duration_min');
            $t->unique(['route_id', 'sequence']);
        });

        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('campaign_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('recurring_schedule_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('route_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('type', 30);                   // single, group, recurring_occurrence, campaign_item, route
            $t->boolean('is_urgent')->default(false);
            $t->string('title', 200);
            $t->foreignId('service_type_id')->constrained()->restrictOnDelete();
            $t->text('description')->nullable();
            $t->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('retail_location_id')->nullable()->constrained()->restrictOnDelete();
            $t->geography('location', subtype: 'point', srid: 4326);
            $t->string('address', 500)->nullable();
            $t->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->unsignedSmallInteger('required_workers');
            $t->unsignedSmallInteger('booked_count')->default(0);
            $t->unsignedBigInteger('pay_per_worker_iqd');
            $t->json('required_skills')->nullable();
            $t->unsignedTinyInteger('min_experience_years')->default(0);
            $t->decimal('min_rating', 3, 2)->nullable();
            $t->boolean('allow_unrated')->default(true);
            $t->unsignedInteger('max_distance_m')->nullable();
            $t->string('assignment_method', 20);      // instant, application, direct
            $t->string('payment_term', 20);           // immediate, end_of_day, weekly, biweekly, monthly, custom_days
            $t->unsignedSmallInteger('payment_term_days')->nullable();
            $t->text('sop_summary')->nullable();
            $t->json('photo_requirements')->nullable();
            $t->string('posting_status', 30)->default('draft');
            $t->dateTime('published_at')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->foreignId('created_by_membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->timestamps();
            $t->spatialIndex('location');
            $t->index(['posting_status', 'starts_at']);
            $t->index(['organization_id', 'posting_status', 'starts_at']);
            $t->index('campaign_id');
            $t->unique(['recurring_schedule_id', 'starts_at']);   // one occurrence per schedule per start time
        });
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_booked_le_required CHECK (booked_count <= required_workers)');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_ends_after_starts CHECK (ends_at > starts_at)');

        Schema::create('task_slots', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('slot_no');
            $t->string('execution_status', 30)->default('open');   // open, held, booked, cancelled
            $t->unsignedBigInteger('current_assignment_id')->nullable();
            $t->unsignedBigInteger('held_by_offer_id')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->unique(['task_id', 'slot_no']);
            $t->index(['task_id', 'execution_status']);
        });

        Schema::create('applications', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->foreignId('worker_profile_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('submitted');  // submitted, withdrawn, selected, rejected, expired
            $t->string('note', 500)->nullable();
            $t->decimal('match_score', 5, 4)->nullable();
            $t->timestamps();
            $t->unique(['task_id', 'worker_profile_id']);
        });

        Schema::create('offers', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            // RESTRICT: MySQL forbids cascading actions on base columns of stored generated columns (pending_key).
            $t->foreignId('task_id')->constrained()->restrictOnDelete();
            $t->foreignId('task_slot_id')->constrained()->restrictOnDelete();
            $t->foreignId('worker_profile_id')->constrained()->restrictOnDelete();
            $t->string('kind', 30);                      // direct, application_selection, waitlist_hold, replacement
            $t->string('status', 20)->default('pending'); // pending, accepted, declined, expired, revoked
            $t->dateTime('expires_at');
            $t->foreignId('created_by_membership_id')->nullable()->constrained('organization_memberships')->restrictOnDelete();
            $t->timestamps();
            $t->string('pending_key', 60)->nullable()->storedAs("IF(status = 'pending', CONCAT(task_id, '-', worker_profile_id), NULL)");
            $t->unique('pending_key');
            $t->index(['status', 'expires_at']);
            $t->index(['worker_profile_id', 'status']);
        });

        Schema::create('assignments', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_id')->constrained()->restrictOnDelete();
            $t->foreignId('task_slot_id')->constrained()->restrictOnDelete();
            $t->foreignId('worker_profile_id')->constrained()->restrictOnDelete();
            $t->string('method', 20);                    // instant, application, direct, waitlist, replacement
            $t->string('status', 30)->default('active'); // active, cancelled_by_worker, cancelled_by_requester, cancelled_by_platform, no_show, completed
            $t->dateTime('booked_at');
            $t->dateTime('cancelled_at')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->integer('cancel_notice_minutes')->nullable();   // minutes before start; drives Phase 3/4 cancellation rules
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->timestamps();
            // One active worker per slot; a worker at most once per task (DATABASE_ERD §5, REQ-ASG-004).
            $t->unsignedBigInteger('active_slot_key')->nullable()->storedAs("IF(status = 'active', task_slot_id, NULL)");
            $t->string('active_task_worker_key', 40)->nullable()->storedAs("IF(status IN ('active', 'completed'), CONCAT(task_id, '-', worker_profile_id), NULL)");
            $t->unique('active_slot_key');
            $t->unique('active_task_worker_key');
            $t->index(['worker_profile_id', 'status', 'starts_at', 'ends_at']);
        });

        Schema::create('task_terms_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('assignment_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('task_slot_id')->constrained()->restrictOnDelete();
            $t->json('terms');
            $t->char('terms_hash', 64);
            $t->dateTime('accepted_at');
        });

        Schema::create('waitlist_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->foreignId('worker_profile_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('waiting');  // waiting, offered, left, expired
            $t->timestamps();
            $t->unique(['task_id', 'worker_profile_id']);
        });

        Schema::create('favorite_workers', function (Blueprint $t) {
            $t->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignId('worker_profile_id')->constrained()->cascadeOnDelete();
            $t->foreignId('added_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->primary(['organization_id', 'worker_profile_id']);
        });

        // REQ-MAT-006: matching features and outcomes for future AI work; no PII beyond ids.
        Schema::create('matching_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->foreignId('worker_profile_id')->constrained()->cascadeOnDelete();
            $t->string('event', 20);                    // notified, viewed, applied, booked, cancelled
            $t->decimal('score', 5, 4)->nullable();
            $t->unsignedInteger('distance_m')->nullable();
            $t->unsignedTinyInteger('wave')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['task_id', 'event']);
        });
    }

    public function down(): void
    {
        foreach (['matching_events', 'favorite_workers', 'waitlist_entries', 'task_terms_snapshots', 'assignments', 'offers', 'applications', 'task_slots', 'tasks', 'route_stops', 'routes', 'recurring_schedules', 'campaigns', 'service_types'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
