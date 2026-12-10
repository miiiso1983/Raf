<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $t) {
            $t->id();
            $t->string('key', 60)->unique();
            $t->json('name');
        });

        Schema::create('worker_profiles', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $t->string('first_name', 60);
            $t->string('father_name', 60);
            $t->string('grandfather_name', 60);
            $t->string('family_name', 60);
            $t->string('photo_path')->nullable();
            $t->date('birth_date');
            $t->string('gender', 10)->nullable();
            $t->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $t->foreignId('district_id')->nullable()->constrained()->restrictOnDelete();
            // PRIVATE: exact home location. Never returned outside verification (REQ-VER-003).
            $t->geography('home_location', subtype: 'point', srid: 4326);
            $t->string('transport_mode', 20)->default('none');
            $t->unsignedTinyInteger('experience_years')->default(0);
            $t->text('past_experience')->nullable();
            $t->text('bio')->nullable();
            $t->string('verification_status', 30)->default('profile_incomplete');
            $t->string('level', 20)->default('trainee');
            $t->decimal('reliability_score', 5, 2)->nullable();
            $t->decimal('rating_avg', 3, 2)->nullable();
            $t->unsignedInteger('rating_count')->default(0);
            $t->unsignedInteger('completed_slots')->default(0);
            $t->boolean('is_accepting')->default(true);
            $t->timestamps();
            $t->spatialIndex('home_location');
            $t->index(['verification_status', 'governorate_id']);
        });

        Schema::create('worker_skills', function (Blueprint $t) {
            $t->foreignId('worker_profile_id')->constrained()->cascadeOnDelete();
            $t->foreignId('skill_id')->constrained()->restrictOnDelete();
            $t->string('level', 20)->default('basic');
            $t->timestamp('verified_at')->nullable();
            $t->primary(['worker_profile_id', 'skill_id']);
        });

        Schema::create('worker_areas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('worker_profile_id')->constrained()->cascadeOnDelete();
            $t->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $t->foreignId('district_id')->nullable()->constrained()->restrictOnDelete();
            $t->unique(['worker_profile_id', 'governorate_id', 'district_id']);
        });

        Schema::create('worker_availability', function (Blueprint $t) {
            $t->id();
            $t->foreignId('worker_profile_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('weekday'); // 0=Sunday … 6=Saturday
            $t->time('start_time');
            $t->time('end_time');
            $t->index(['worker_profile_id', 'weekday']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_availability');
        Schema::dropIfExists('worker_areas');
        Schema::dropIfExists('worker_skills');
        Schema::dropIfExists('worker_profiles');
        Schema::dropIfExists('skills');
    }
};
