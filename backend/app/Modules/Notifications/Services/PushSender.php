<?php

namespace App\Modules\Notifications\Services;

/** Push delivery port. FCM adapter lands with mobile release signing (Phase 7); until then pushes are logged. */
interface PushSender
{
    /** @return string sent | skipped | failed */
    public function send(int $userId, string $type, array $data): string;
}
