<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One token per device, rotated on every sign-in (REQ-ACC-006/007, ADR-056). Call inside a transaction. */
class SessionIssuer
{
    /** @param array{device_uid: string, platform: string, app_version?: ?string, os_version?: ?string, push_token?: ?string} $d */
    public function issue(User $user, array $d): string
    {
        $uidHash = hash('sha256', $d['device_uid']);
        $device = DB::table('devices')->where(['user_id' => $user->id, 'device_uid_hash' => $uidHash])->first();
        if ($device && $device->token_id) {
            $user->tokens()->where('id', $device->token_id)->delete(); // rotate token on re-login
        }
        // Web sessions are short (browser storage, ADR-056); app tokens last longer and rotate on every sign-in.
        $expires = $d['platform'] === 'web' ? now()->addHours((int) config('rafgo.auth.web_token_hours')) : now()->addDays((int) config('rafgo.auth.app_token_days'));
        $newToken = $user->createToken($d['platform'].':'.substr($uidHash, 0, 12), ['app'], $expires);
        $values = [
            'platform' => $d['platform'], 'app_version' => $d['app_version'] ?? null, 'os_version' => $d['os_version'] ?? null,
            'push_token' => $d['push_token'] ?? null, 'token_id' => $newToken->accessToken->id,
            'last_seen_at' => now(), 'revoked_at' => null, 'updated_at' => now(),
        ];
        if ($device) {
            DB::table('devices')->where('id', $device->id)->update($values);
        } else {
            DB::table('devices')->insert($values + ['ulid' => (string) Str::ulid(), 'user_id' => $user->id, 'device_uid_hash' => $uidHash, 'created_at' => now()]);
        }

        return $newToken->plainTextToken;
    }

    /** @return array<string, array<int, string>> */
    public static function deviceRules(): array
    {
        return [
            'device.device_uid' => ['required', 'string', 'max:200'],
            'device.platform' => ['required', 'in:ios,android,web'],
            'device.app_version' => ['nullable', 'string', 'max:30'],
            'device.os_version' => ['nullable', 'string', 'max:30'],
            'device.push_token' => ['nullable', 'string', 'max:500'],
        ];
    }
}
