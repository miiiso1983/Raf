<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only (ADR-013). Each row hashes its content plus the previous hash.
        Schema::create('audit_events', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->timestamp('occurred_at', 3);
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->string('actor_type', 20); // user, system, admin
            $t->unsignedBigInteger('context_org_id')->nullable();
            $t->string('action', 100);
            $t->string('entity_type', 60)->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->json('meta')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->string('request_id', 64)->nullable();
            $t->char('prev_hash', 64);
            $t->char('hash', 64)->unique();
            $t->index(['entity_type', 'entity_id']);
            $t->index(['context_org_id', 'occurred_at']);
            $t->index(['actor_user_id', 'occurred_at']);
        });

        // Single-row chain head, locked FOR UPDATE to serialize hash chaining.
        Schema::create('audit_chain_head', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->char('last_hash', 64);
            $t->unsignedBigInteger('last_event_id')->nullable();
        });
        DB::table('audit_chain_head')->insert(['id' => 1, 'last_hash' => str_repeat('0', 64), 'last_event_id' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_chain_head');
        Schema::dropIfExists('audit_events');
    }
};
