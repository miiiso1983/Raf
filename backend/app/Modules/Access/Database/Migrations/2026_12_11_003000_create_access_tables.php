<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('key', 100)->unique();
            $t->string('scope_type', 20); // organization | platform
            $t->string('module', 40);
            $t->boolean('is_sensitive')->default(false);
            $t->json('description')->nullable();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->unsignedBigInteger('organization_id')->nullable(); // NULL = system template / platform role
            $t->unsignedBigInteger('org_key')->storedAs('COALESCE(organization_id, 0)');
            $t->string('scope_type', 20);
            $t->string('key', 60);
            $t->json('name');
            $t->boolean('is_system')->default(false);
            $t->unsignedBigInteger('cloned_from_role_id')->nullable();
            $t->timestamps();
            $t->unique(['org_key', 'scope_type', 'key']);
            $t->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
        });

        Schema::create('role_permissions', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('permission_id')->constrained()->restrictOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        Schema::create('membership_roles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('membership_id')->constrained('organization_memberships')->restrictOnDelete();
            $t->foreignId('role_id')->constrained()->restrictOnDelete();
            $t->string('scope_type', 20)->default('organization'); // organization, branch, region, campaign
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->foreignId('granted_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('granted_at');
            $t->timestamp('revoked_at')->nullable();
            $t->string('active_key', 80)->nullable()->storedAs("IF(revoked_at IS NULL, CONCAT(membership_id,'-',role_id,'-',scope_type,'-',COALESCE(scope_id,0)), NULL)");
            $t->unique('active_key');
            $t->index(['membership_id', 'revoked_at']);
        });

        Schema::create('platform_staff_roles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('role_id')->constrained()->restrictOnDelete();
            $t->json('region_scope')->nullable();
            $t->foreignId('granted_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('granted_at');
            $t->timestamp('revoked_at')->nullable();
            $t->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_staff_roles');
        Schema::dropIfExists('membership_roles');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
    }
};
