<?php

namespace App\Modules\Notifications\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LogPushSender implements PushSender
{
    public function send(int $userId, string $type, array $data): string
    {
        $hasToken = DB::table('devices')->where('user_id', $userId)->whereNull('revoked_at')->whereNotNull('push_token')->exists();
        if (! $hasToken) {
            return 'skipped';
        }
        if (! app()->environment('testing')) {
            Log::info("[DEV PUSH] user {$userId} {$type}");
        }

        return 'sent';
    }
}
