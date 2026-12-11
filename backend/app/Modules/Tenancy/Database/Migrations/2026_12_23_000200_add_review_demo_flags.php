<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-068: store-review demo accounts live beside real data but never meet it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', fn (Blueprint $t) => $t->boolean('is_demo')->default(false)->after('verification_status'));
        Schema::table('worker_profiles', fn (Blueprint $t) => $t->boolean('is_demo')->default(false)->after('verification_status'));
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn('is_demo'));
        Schema::table('worker_profiles', fn (Blueprint $t) => $t->dropColumn('is_demo'));
    }
};
