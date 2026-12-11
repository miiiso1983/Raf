<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 6 — RafGo Academy (REQ-ACD-001..004), training rules on tasks, Passport portfolio (REQ-PSP-001). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->nullable()->constrained();   // null = platform course
            $t->string('kind', 20);                 // orientation, professional (platform) · company (organization)
            $t->json('title');
            $t->json('summary')->nullable();
            $t->string('status', 12)->default('draft');   // draft, published, archived
            $t->unsignedTinyInteger('passing_score')->default(70);
            $t->unsignedSmallInteger('estimated_minutes')->default(15);
            $t->foreignId('created_by_user_id')->constrained('users');
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'kind']);
        });
        Schema::create('lessons', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('course_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('kind', 12);                 // text, video, document
            $t->json('title');
            $t->json('body')->nullable();
            $t->string('video_url', 500)->nullable();
            $t->string('document_path')->nullable();
            $t->unsignedSmallInteger('duration_min')->default(3);
        });
        Schema::create('quiz_questions', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('course_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->json('prompt');
            $t->json('options');                    // [{ar, en}, …]
            $t->json('correct');                    // [index, …] — never sent to workers
        });
        Schema::create('enrollments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('course_id')->constrained();
            $t->foreignId('worker_profile_id')->constrained();
            $t->string('status', 12)->default('in_progress');   // in_progress, passed
            $t->json('completed_lessons');
            $t->unsignedTinyInteger('best_score')->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('started_at');
            $t->timestamp('passed_at')->nullable();
            $t->unique(['course_id', 'worker_profile_id']);
        });
        Schema::create('quiz_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrollment_id')->constrained();
            $t->json('answers');
            $t->unsignedTinyInteger('score');
            $t->boolean('passed');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['enrollment_id', 'created_at']);
        });
        Schema::create('certificates', function (Blueprint $t) {
            $t->id();
            $t->string('code', 24)->unique();
            $t->foreignId('worker_profile_id')->constrained();
            $t->foreignId('course_id')->constrained();
            $t->unsignedTinyInteger('score');
            $t->timestamp('issued_at');
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoke_reason', 500)->nullable();
            $t->unique(['worker_profile_id', 'course_id']);
        });
        Schema::create('task_required_courses', function (Blueprint $t) {
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->foreignId('course_id')->constrained();
            $t->primary(['task_id', 'course_id']);
        });
        Schema::create('portfolio_items', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('worker_profile_id')->constrained();
            $t->string('title', 120);
            $t->string('description', 1000)->nullable();
            $t->string('photo_path');
            $t->string('status', 12)->default('pending');   // pending, approved, rejected
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->timestamp('reviewed_at')->nullable();
            $t->string('reject_reason', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['portfolio_items', 'task_required_courses', 'certificates', 'quiz_attempts', 'enrollments', 'quiz_questions', 'lessons', 'courses'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
