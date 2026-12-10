<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Notification Center (REQ-NTF-001..003). In-app is the record; push/SMS/email are delivery channels. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('category', 30);       // tasks, booking, verification, account, finance
            $t->string('type', 60);           // e.g. task.available, offer.received
            $t->json('data');                 // ids and params; text is rendered client-side from type + locale
            $t->string('dedup_key', 191)->unique();   // (user, event, entity) — REQ-NTF-003
            $t->boolean('mandatory')->default(false);
            $t->dateTime('read_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'read_at', 'id']);
        });

        Schema::create('notification_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_notification_id')->constrained()->cascadeOnDelete();
            $t->string('channel', 20);        // push, sms, email, whatsapp
            $t->string('status', 20);         // sent, skipped, failed
            $t->string('detail', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['user_notification_id', 'channel']);
        });

        Schema::create('notification_preferences', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('category', 30);
            $t->string('channel', 20);
            $t->boolean('enabled');
            $t->timestamps();
            $t->primary(['user_id', 'category', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('user_notifications');
    }
};
