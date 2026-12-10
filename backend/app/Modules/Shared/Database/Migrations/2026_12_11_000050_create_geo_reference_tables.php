<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governorates', function (Blueprint $t) {
            $t->id();
            $t->string('code', 3)->unique();
            $t->json('name');
            $t->boolean('is_kri')->default(false);
        });
        Schema::create('districts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $t->string('code', 20)->unique();
            $t->json('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('districts');
        Schema::dropIfExists('governorates');
    }
};
