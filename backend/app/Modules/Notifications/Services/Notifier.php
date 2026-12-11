<?php

namespace App\Modules\Notifications\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notification Center (REQ-NTF-001..003). Every notification is stored in-app once per dedup key
 * (user, event, entity); push is a delivery channel that respects preferences unless the category is mandatory.
 */
class Notifier
{
    /** Categories the user cannot switch off entirely (REQ-NTF-002). */
    public const MANDATORY = ['booking', 'account', 'payments'];

    public const CATEGORIES = ['tasks', 'booking', 'verification', 'account', 'payments', 'approvals', 'messages', 'trust', 'academy', 'growth'];

    public function __construct(private PushSender $push) {}

    /** @return bool true when a new notification was created (false when the dedup key already existed) */
    public function notify(int $userId, string $category, string $type, array $data, string $dedupKey): bool
    {
        $mandatory = in_array($category, self::MANDATORY, true);
        $inserted = DB::table('user_notifications')->insertOrIgnore([
            'ulid' => (string) Str::ulid(), 'user_id' => $userId, 'category' => $category, 'type' => $type,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'dedup_key' => substr("$userId:$dedupKey", 0, 191),
            'mandatory' => $mandatory, 'created_at' => now(),
        ]);
        if (! $inserted) {
            return false;
        }
        $id = DB::table('user_notifications')->where('dedup_key', substr("$userId:$dedupKey", 0, 191))->value('id');
        if ($mandatory || $this->channelEnabled($userId, $category, 'push')) {
            $result = $this->push->send($userId, $type, $data);
            DB::table('notification_deliveries')->insertOrIgnore([
                'user_notification_id' => $id, 'channel' => 'push', 'status' => $result, 'created_at' => now(),
            ]);
        }

        return true;
    }

    public function channelEnabled(int $userId, string $category, string $channel): bool
    {
        $pref = DB::table('notification_preferences')->where(['user_id' => $userId, 'category' => $category, 'channel' => $channel])->value('enabled');

        return $pref === null ? true : (bool) $pref;
    }
}
