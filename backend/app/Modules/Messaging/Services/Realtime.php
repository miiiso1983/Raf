<?php

namespace App\Modules\Messaging\Services;

use Illuminate\Support\Facades\Log;

/**
 * Live delivery port (REQ-MSG-001). Production plugs a Pusher-protocol server (Laravel Reverb) here at deployment;
 * until then events are only noted (channel + event + ids, never message content) and the apps poll.
 */
class Realtime
{
    public function publish(string $channel, string $event, array $ids): void
    {
        if (config('rafgo.realtime.log', false)) {
            Log::debug('realtime', ['channel' => $channel, 'event' => $event] + $ids);
        }
    }

    /** Pusher-protocol private channel signature: HMAC-SHA256("socket_id:channel", secret) (REQ-MSG-003). */
    public function sign(string $socketId, string $channel): ?string
    {
        $key = config('rafgo.realtime.key');
        $secret = config('rafgo.realtime.secret');
        if (! $key || ! $secret) {
            return null;
        }

        return $key.':'.hash_hmac('sha256', $socketId.':'.$channel, $secret);
    }
}
