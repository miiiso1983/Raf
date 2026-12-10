<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verification_cases', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('subject_type', 30); // worker_profile | organization
            $t->unsignedBigInteger('subject_id');
            $t->string('status', 30);       // verification_pending, under_review, info_requested, verified, rejected
            $t->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('assigned_to_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('submitted_at');
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_reason_code', 60)->nullable();
            $t->text('decision_note')->nullable();
            $t->timestamp('sla_due_at');
            // At most one open case per subject.
            $t->string('open_key', 60)->nullable()->storedAs("IF(status IN ('verification_pending','under_review','info_requested'), CONCAT(subject_type,'-',subject_id), NULL)");
            $t->unique('open_key');
            $t->timestamps();
            $t->index(['status', 'sla_due_at']);
            $t->index(['subject_type', 'subject_id']);
        });

        Schema::create('verification_documents', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('subject_type', 30);
            $t->unsignedBigInteger('subject_id');
            $t->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $t->string('doc_type', 40);
            $t->string('disk', 20);
            $t->string('storage_path');
            $t->char('sha256', 64);
            $t->string('mime', 100);
            $t->unsignedInteger('bytes');
            $t->char('id_number_hash', 64)->nullable()->index(); // HMAC, duplicate-account signal
            $t->date('expires_on')->nullable();
            $t->timestamp('purged_at')->nullable();
            $t->timestamps();
            $t->index(['subject_type', 'subject_id']);
        });

        Schema::create('verification_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('case_id')->constrained('verification_cases')->restrictOnDelete();
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30);
            $t->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('reason_code', 60)->nullable();
            $t->text('note')->nullable();
            $t->timestamp('created_at', 3);
        });

        Schema::create('document_access_log', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained('verification_documents')->restrictOnDelete();
            $t->foreignId('viewer_user_id')->constrained('users')->restrictOnDelete();
            $t->string('purpose', 60);
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_access_log');
        Schema::dropIfExists('verification_events');
        Schema::dropIfExists('verification_documents');
        Schema::dropIfExists('verification_cases');
    }
};
