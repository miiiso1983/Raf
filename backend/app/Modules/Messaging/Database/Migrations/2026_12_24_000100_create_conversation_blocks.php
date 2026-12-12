<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Blocking between a worker and an organization (app store rule for user-generated content). One row per side that blocked. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_blocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->foreignId('worker_profile_id')->constrained();
            $t->string('blocker_side', 12);               // worker, organization
            $t->foreignId('blocked_by_user_id')->constrained('users');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['organization_id', 'worker_profile_id', 'blocker_side'], 'conversation_blocks_pair_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_blocks');
    }
};
