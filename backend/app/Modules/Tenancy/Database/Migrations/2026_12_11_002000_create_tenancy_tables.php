<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('type', 20); // fmcg_company, retailer, retail_chain
            $t->string('legal_name');
            $t->json('trade_name');
            $t->string('logo_path')->nullable();
            $t->string('registration_number', 60)->nullable();
            $t->string('tax_id', 60)->nullable();
            $t->foreignId('governorate_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('address', 500)->nullable();
            $t->string('billing_email')->nullable();
            $t->string('billing_contact')->nullable();
            $t->string('verification_status', 30)->default('registered');
            $t->timestamp('verified_at')->nullable();
            $t->string('timezone', 40)->default('Asia/Baghdad');
            $t->string('settings_profile', 20)->default('simple'); // simple | enterprise (MDP §34)
            $t->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['type', 'verification_status']);
        });

        Schema::create('regions', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->json('name');
            $t->json('governorate_ids')->nullable();
            $t->timestamps();
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('retail_location_id')->nullable()->index();
            $t->json('name');
            $t->geography('location', subtype: 'point', srid: 4326);
            $t->string('address', 500)->nullable();
            $t->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $t->foreignId('district_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('region_id')->nullable()->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('manager_membership_id')->nullable();
            $t->json('working_hours')->nullable();
            $t->string('status', 20)->default('active');
            $t->timestamps();
            $t->softDeletes();
            $t->spatialIndex('location');
            $t->index(['organization_id', 'region_id']);
        });

        Schema::create('organization_memberships', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('active'); // invited, active, suspended, left
            $t->string('title')->nullable();
            $t->foreignId('invited_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('joined_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'user_id']);
            $t->index(['user_id', 'status']);
        });

        Schema::create('invitations', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('phone_e164', 16);
            $t->json('grants'); // [{role_key, scope_type, scope_id}]
            $t->char('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['phone_e164', 'accepted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('organization_memberships');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('regions');
        Schema::dropIfExists('organizations');
    }
};
