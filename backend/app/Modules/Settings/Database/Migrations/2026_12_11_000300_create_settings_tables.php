<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 100)->unique();
            $t->json('value');
            $t->string('value_type', 20); // int, decimal, bool, string, json
            $t->string('status', 20);     // approved | proposed (MDP §44)
            $t->string('category', 40);
            $t->boolean('allows_org_override')->default(false);
            $t->boolean('is_financial')->default(false);
            $t->json('description')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        Schema::create('settings_history', function (Blueprint $t) {
            $t->id();
            $t->string('key', 100)->index();
            $t->unsignedInteger('version');
            $t->json('old_value')->nullable();
            $t->json('new_value');
            $t->string('old_status', 20)->nullable();
            $t->string('new_status', 20);
            $t->string('reason', 500);
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->timestamp('effective_from', 3);
            $t->timestamp('created_at', 3);
            $t->unique(['key', 'version']);
        });

        Schema::create('organization_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id');
            $t->string('key', 100);
            $t->json('value');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_settings');
        Schema::dropIfExists('settings_history');
        Schema::dropIfExists('settings');
    }
};
