<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->string('idem_key', 64);
            $t->char('request_hash', 64);
            $t->string('status', 20);
            $t->unsignedSmallInteger('response_status')->nullable();
            $t->longText('response_body')->nullable();
            $t->string('response_content_type', 100)->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('created_at')->nullable();
            $t->primary(['user_id', 'idem_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
