<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 6 — Messaging (REQ-MSG-001..003): task, campaign group, direct and support conversations. Bodies are encrypted at rest. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('type', 12);                       // task, campaign, direct, support
            $t->foreignId('organization_id')->nullable()->constrained();
            $t->foreignId('worker_profile_id')->nullable()->constrained();
            $t->foreignId('task_id')->nullable()->constrained();
            $t->foreignId('campaign_id')->nullable()->constrained();
            $t->foreignId('user_id')->nullable()->constrained();   // support: the person asking
            $t->string('subject', 200)->nullable();
            $t->string('status', 10)->default('open');    // open, closed (support)
            $t->foreignId('created_by_user_id')->constrained('users');
            $t->timestamp('last_message_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'last_message_at']);
            $t->index(['worker_profile_id', 'last_message_at']);
            $t->index(['type', 'status', 'last_message_at']);
        });
        // One conversation per task and worker, per campaign, per organization–worker pair (direct).
        DB::statement("ALTER TABLE conversations ADD COLUMN unique_key VARCHAR(80) GENERATED ALWAYS AS (CASE type WHEN 'task' THEN CONCAT('t:', task_id, ':', worker_profile_id) WHEN 'campaign' THEN CONCAT('c:', campaign_id) WHEN 'direct' THEN CONCAT('d:', organization_id, ':', worker_profile_id) ELSE NULL END) STORED, ADD UNIQUE KEY conversation_unique (unique_key)");

        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('conversation_id')->constrained();
            $t->foreignId('sender_user_id')->nullable()->constrained('users');
            $t->string('sender_side', 12);                // worker, organization, staff, user, system
            $t->string('kind', 12);                       // text, image, document, voice, system
            $t->text('body_enc')->nullable();
            $t->boolean('masked')->default(false);        // phone numbers hidden before a confirmed booking (REQ-MSG-002)
            $t->string('attachment_path')->nullable();
            $t->string('attachment_mime', 80)->nullable();
            $t->unsignedInteger('attachment_size')->nullable();
            $t->string('client_uuid', 40)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['conversation_id', 'sender_user_id', 'client_uuid']);
            $t->index(['conversation_id', 'id']);
        });

        Schema::create('conversation_reads', function (Blueprint $t) {
            $t->foreignId('conversation_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('side', 12);
            $t->unsignedBigInteger('last_read_message_id');
            $t->timestamp('updated_at');
            $t->primary(['conversation_id', 'user_id']);
            $t->index(['conversation_id', 'side', 'last_read_message_id'], 'conv_reads_side_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_reads');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
    }
};
