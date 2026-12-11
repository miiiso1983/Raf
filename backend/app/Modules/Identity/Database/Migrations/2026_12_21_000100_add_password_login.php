<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ADR-060: username + password sign-in, e-mail verified with a one-time code at first sign-up. Phone OTP stays available.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('username', 30)->nullable()->unique()->after('ulid');
        });

        Schema::create('email_codes', function (Blueprint $t) {
            $t->id();
            $t->string('email', 191);
            $t->string('purpose', 20);              // register, reset
            $t->string('code_hash', 64);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('consumed_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at');
            $t->index(['email', 'purpose', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_codes');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('username'));
    }
};
