<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('phone_e164', 16)->unique();
            $t->timestamp('phone_verified_at')->nullable();
            $t->string('email')->nullable()->unique();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password')->nullable();
            $t->string('full_name_ar')->nullable();
            $t->string('full_name_en')->nullable();
            $t->string('locale', 5)->default('ar');
            $t->string('timezone', 40)->default('Asia/Baghdad');
            $t->string('status', 30)->default('active'); // active, locked, deletion_pending, anonymized
            $t->text('mfa_secret')->nullable();          // encrypted cast
            $t->timestamp('mfa_enabled_at')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamp('deletion_requested_at')->nullable();
            $t->rememberToken();
            $t->timestamps();
            $t->index('status');
        });

        Schema::create('otp_challenges', function (Blueprint $t) {
            $t->id();
            $t->string('phone_e164', 16);
            $t->string('purpose', 30);
            $t->string('code_hash', 64);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('consumed_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('device_uid_hash', 64)->nullable();
            $t->timestamp('created_at');
            $t->index(['phone_e164', 'purpose', 'created_at']);
            $t->index(['ip', 'created_at']);
        });

        Schema::create('devices', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('device_uid_hash', 64);
            $t->string('platform', 10);
            $t->string('app_version', 30)->nullable();
            $t->string('os_version', 30)->nullable();
            $t->string('push_token', 500)->nullable();
            $t->json('integrity_verdict')->nullable();
            $t->boolean('is_rooted')->nullable();
            $t->boolean('mock_location_seen')->default(false);
            $t->unsignedBigInteger('token_id')->nullable(); // current Sanctum token for this device
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'device_uid_hash']);
            $t->index('device_uid_hash');
        });

        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('devices');
        Schema::dropIfExists('otp_challenges');
        Schema::dropIfExists('users');
    }
};
