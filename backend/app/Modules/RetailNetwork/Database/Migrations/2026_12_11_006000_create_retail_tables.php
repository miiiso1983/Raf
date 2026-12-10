<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retail_locations', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('retail_code', 16)->unique(); // public Retail ID, immutable (REQ-RTL-001)
            $t->json('name');
            $t->string('name_normalized', 255);
            $t->string('store_type', 20);
            $t->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $t->foreignId('district_id')->nullable()->constrained()->restrictOnDelete();
            $t->geography('location', subtype: 'point', srid: 4326);
            $t->string('address', 500)->nullable();
            $t->json('opening_hours')->nullable();
            $t->string('size_band', 10)->nullable();
            $t->json('categories')->nullable();
            $t->foreignId('parent_location_id')->nullable()->constrained('retail_locations')->restrictOnDelete();
            $t->foreignId('owner_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $t->string('verification_status', 20)->default('unverified'); // unverified, verified, rejected, merged
            $t->foreignId('merged_into_id')->nullable()->constrained('retail_locations')->restrictOnDelete();
            $t->string('source', 20); // admin, company, worker, owner, import
            $t->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('created_by_org_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $t->timestamps();
            $t->spatialIndex('location');
            $t->index('name_normalized');
            $t->index(['governorate_id', 'district_id']);
            $t->index('verification_status');
        });

        Schema::create('retail_claims', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('retail_location_id')->constrained()->restrictOnDelete();
            $t->foreignId('claimant_user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('pending'); // pending, approved, rejected
            $t->text('evidence_note')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->unsignedBigInteger('pending_key')->nullable()->storedAs("IF(status = 'pending', retail_location_id, NULL)");
            $t->unique('pending_key');
            $t->timestamps();
        });

        Schema::create('retail_merges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('survivor_id')->constrained('retail_locations')->restrictOnDelete();
            $t->foreignId('merged_id')->unique()->constrained('retail_locations')->restrictOnDelete();
            $t->foreignId('merged_by')->constrained('users')->restrictOnDelete();
            $t->string('reason', 500);
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retail_merges');
        Schema::dropIfExists('retail_claims');
        Schema::dropIfExists('retail_locations');
    }
};
