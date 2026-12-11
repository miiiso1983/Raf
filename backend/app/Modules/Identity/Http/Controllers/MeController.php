<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Http\Resources\MeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MeController
{
    public function show(Request $request): MeResource
    {
        return new MeResource($request->user());
    }

    public function update(Request $request, AuditLogger $audit): MeResource
    {
        $data = $request->validate([
            'full_name_ar' => ['sometimes', 'nullable', 'string', 'max:150'],
            'full_name_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            'locale' => ['sometimes', 'in:ar,en,ku'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:190', 'unique:users,email,'.$request->user()->id],
        ]);
        $user = $request->user();
        $before = $user->only(array_keys($data));
        if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
            $user->email_verified_at = null;
        }
        $user->fill($data)->save();
        $audit->record('user.profile_updated', $user, $before, $user->only(array_keys($data)));

        return new MeResource($user);
    }

    public function devices(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken()?->id;
        $rows = DB::table('devices')->where('user_id', $request->user()->id)->whereNull('revoked_at')->orderByDesc('last_seen_at')->get();

        return response()->json(['data' => $rows->map(fn ($d) => [
            'id' => $d->ulid, 'platform' => $d->platform, 'app_version' => $d->app_version,
            'last_seen_at' => $d->last_seen_at, 'is_current' => $current && $d->token_id === $current,
        ])]);
    }

    public function revokeDevice(Request $request, string $device, AuditLogger $audit): JsonResponse
    {
        $row = DB::table('devices')->where(['user_id' => $request->user()->id, 'ulid' => $device])->first();
        abort_if(! $row, 404);
        if ($row->token_id) {
            $request->user()->tokens()->where('id', $row->token_id)->delete();
        }
        DB::table('devices')->where('id', $row->id)->update(['token_id' => null, 'revoked_at' => now()]);
        $audit->record('auth.device_revoked', $request->user(), null, ['device' => $device]);

        return response()->json(null, 204);
    }

    /** REQ-ACC-008: request deletion; anonymization runs after the grace period. */
    public function requestDeletion(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        $user->forceFill(['status' => 'deletion_pending', 'deletion_requested_at' => now()])->save();
        $audit->record('user.deletion_requested', $user);

        return response()->json(['status' => 'deletion_pending'], 202);
    }

    /** PUT /me/push-token — the app registers (or clears) its Firebase token for the device of this session (ADR-067). */
    public function pushToken(Request $request): JsonResponse
    {
        $data = $request->validate(['push_token' => ['present', 'nullable', 'string', 'max:500']]);
        $tokenId = $request->user()->currentAccessToken()?->id;
        $n = $tokenId ? DB::table('devices')->where(['user_id' => $request->user()->id, 'token_id' => $tokenId])->whereNull('revoked_at')
            ->update(['push_token' => $data['push_token'], 'updated_at' => now()]) : 0;
        if ($data['push_token'] !== null) {
            // A token belongs to one installation: another account that signed in on this phone earlier stops receiving it.
            DB::table('devices')->where('push_token', $data['push_token'])->where('user_id', '!=', $request->user()->id)->update(['push_token' => null]);
        }

        return response()->json(['registered' => $n > 0]);
    }
}
