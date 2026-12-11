<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Http\Resources\MeResource;
use App\Modules\Identity\Services\OtpService;
use App\Modules\Identity\Support\Phone;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Trust\Services\RiskCenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuthController
{
    public function __construct(private OtpService $otp, private AuditLogger $audit) {}

    /** POST /auth/otp/request — same 202 response whether or not the phone is registered. */
    public function requestOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'purpose' => ['required', 'in:login'],
            'device_uid' => ['nullable', 'string', 'max:200'],
        ]);
        $phone = Phone::normalize($data['phone']) ?? throw DomainError::make('auth.phone_invalid', 422);
        $this->otp->request($phone, $data['purpose'], $request->ip(), isset($data['device_uid']) ? hash('sha256', $data['device_uid']) : null, app()->getLocale());

        return response()->json(['status' => 'sent'], 202);
    }

    /** POST /auth/otp/verify — creates the account on first login (REQ-ACC-001/003), one token per device (REQ-ACC-006/007). */
    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'code' => ['required', 'digits:6'],
            'device.device_uid' => ['required', 'string', 'max:200'],
            'device.platform' => ['required', 'in:ios,android,web'],
            'device.app_version' => ['nullable', 'string', 'max:30'],
            'device.os_version' => ['nullable', 'string', 'max:30'],
            'device.push_token' => ['nullable', 'string', 'max:500'],
            // Device integrity reported by the app (rooted / jailbroken / emulator); a Risk Center signal only, never a block (REQ-RSK-001).
            'device.integrity' => ['nullable', 'array'],
            'device.integrity.rooted' => ['nullable', 'boolean'],
            'device.integrity.emulator' => ['nullable', 'boolean'],
        ]);
        $phone = Phone::normalize($data['phone']) ?? throw DomainError::make('auth.phone_invalid', 422);
        $this->otp->verify($phone, 'login', $data['code']);

        [$user, $token, $isNew] = DB::transaction(function () use ($phone, $data) {
            $user = User::where('phone_e164', $phone)->lockForUpdate()->first();
            $isNew = false;
            if (! $user) {
                $user = new User(['phone_e164' => $phone, 'locale' => app()->getLocale()]);
                $isNew = true;
            }
            if (in_array($user->status, ['locked', 'anonymized'], true)) {
                throw DomainError::make('auth.account_unavailable', 403);
            }
            $user->phone_verified_at ??= now();
            $user->last_login_at = now();
            $user->save();

            $d = $data['device'];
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

            return [$user, $newToken->plainTextToken, $isNew];
        });

        $integrity = array_keys(array_filter($data['device']['integrity'] ?? []));
        if ($integrity) {
            app(RiskCenter::class)->signal('user', $user->id, 'device_integrity', 'low', ['flags' => $integrity, 'platform' => $data['device']['platform']], 'di:'.$user->id.':'.implode(',', $integrity).':'.now()->format('o-W'));
        }
        $this->audit->record($isNew ? 'auth.registered' : 'auth.login', $user, null, null, ['platform' => $data['device']['platform']], $user->id);

        return response()->json(['token' => $token, 'user' => new MeResource($user->fresh())], $isNew ? 201 : 200);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            DB::table('devices')->where('token_id', $token->id)->update(['token_id' => null, 'revoked_at' => now()]);
            $token->delete();
        }

        return response()->json(null, 204);
    }
}
