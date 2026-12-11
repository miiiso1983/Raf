<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Http\Resources\MeResource;
use App\Modules\Identity\Services\EmailCodeService;
use App\Modules\Identity\Services\SessionIssuer;
use App\Modules\Identity\Support\Phone;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;

/**
 * Username / e-mail + password sign-in (ADR-060). Sign-up confirms the e-mail with a one-time code before the first
 * session; password reset uses the same codes. Answers never reveal whether an e-mail or username exists, except where
 * the person must choose another one at sign-up.
 */
class PasswordAuthController
{
    public function __construct(private EmailCodeService $codes, private SessionIssuer $sessions, private AuditLogger $audit) {}

    /** POST /auth/register — creates (or refreshes) an unconfirmed account and e-mails a code. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'min:2', 'max:120'],
            'username' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[A-Za-z0-9_.]+$/'],
            'email' => ['required', 'email:rfc', 'max:191'],
            'phone' => ['required', 'string', 'max:20'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'account_type' => ['nullable', 'in:company,promoter'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $username = mb_strtolower($data['username']);
        $phone = Phone::normalize($data['phone']) ?? throw DomainError::make('auth.phone_invalid', 422);

        DB::transaction(function () use ($data, $email, $username, $phone) {
            $byEmail = User::where('email', $email)->lockForUpdate()->first();
            if ($byEmail && $byEmail->email_verified_at) {
                throw DomainError::make('auth.email_taken', 422);
            }
            // An unconfirmed sign-up can be repeated (typo, lost code); confirmed usernames and phones belong to their owners.
            $taken = fn (string $col, string $v) => User::where($col, $v)->when($byEmail, fn ($q) => $q->where('id', '!=', $byEmail->id))->exists();
            if ($taken('username', $username)) {
                throw DomainError::make('auth.username_taken', 422);
            }
            if ($taken('phone_e164', $phone)) {
                throw DomainError::make('auth.phone_taken', 422);
            }
            $user = $byEmail ?? new User(['locale' => app()->getLocale()]);
            $user->forceFill([
                'email' => $email, 'username' => $username, 'phone_e164' => $phone,
                'full_name_ar' => $data['full_name'], 'password' => Hash::make($data['password']),
                'signup_type' => $data['account_type'] ?? null,
            ])->save();
        });
        $this->codes->send($email, 'register', $request->ip(), app()->getLocale());

        return response()->json(['status' => 'code_sent', 'email' => $email], 202);
    }

    /** POST /auth/register/resend */
    public function resend(Request $request): JsonResponse
    {
        $email = mb_strtolower(trim($request->validate(['email' => ['required', 'email', 'max:191']])['email']));
        $user = User::where('email', $email)->first();
        if ($user && ! $user->email_verified_at) {
            $this->codes->send($email, 'register', $request->ip(), app()->getLocale());
        }

        return response()->json(['status' => 'code_sent'], 202);
    }

    /** POST /auth/register/verify — confirms the e-mail and opens the first session. */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:191'], 'code' => ['required', 'digits:6']] + SessionIssuer::deviceRules());
        $email = mb_strtolower(trim($data['email']));
        $this->codes->verify($email, 'register', $data['code']);

        [$user, $token] = DB::transaction(function () use ($email, $data) {
            $user = User::where('email', $email)->lockForUpdate()->firstOrFail();
            $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now(), 'last_login_at' => now()])->save();

            return [$user, $this->sessions->issue($user, $data['device'])];
        });
        $this->audit->record('auth.registered', $user, null, null, ['platform' => $data['device']['platform'], 'method' => 'email'], $user->id);

        return response()->json(['token' => $token, 'user' => new MeResource($user->fresh())], 201);
    }

    /** POST /auth/login — username or e-mail + password; 5 wrong tries per account and address lock it for a minute. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['login' => ['required', 'string', 'max:191'], 'password' => ['required', 'string', 'max:200']] + SessionIssuer::deviceRules());
        $login = mb_strtolower(trim($data['login']));
        $key = 'pw-login:'.sha1($login.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw DomainError::make('auth.too_many_logins', 429, ['seconds' => RateLimiter::availableIn($key)]);
        }
        $user = User::where(str_contains($login, '@') ? 'email' : 'username', $login)->first();
        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, 60);
            throw DomainError::make('auth.bad_credentials', 422);
        }
        RateLimiter::clear($key);
        if (in_array($user->status, ['locked', 'anonymized'], true)) {
            throw DomainError::make('auth.account_unavailable', 403);
        }
        if (! $user->email_verified_at) {
            try {
                $this->codes->send($user->email, 'register', $request->ip(), app()->getLocale());
            } catch (DomainError) {
                // A code was sent moments ago (resend cooldown): the person can use that one.
            }
            throw DomainError::make('auth.email_unverified', 403, [], ['email' => $user->email]);
        }
        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => Hash::make($data['password'])]);
        }
        $token = DB::transaction(function () use ($user, $data) {
            $user->forceFill(['last_login_at' => now()])->save();

            return $this->sessions->issue($user, $data['device']);
        });
        $this->audit->record('auth.login', $user, null, null, ['platform' => $data['device']['platform'], 'method' => 'password'], $user->id);

        return response()->json(['token' => $token, 'user' => new MeResource($user->fresh())]);
    }

    /** POST /auth/password/forgot — always 202. */
    public function forgot(Request $request): JsonResponse
    {
        $email = mb_strtolower(trim($request->validate(['email' => ['required', 'email', 'max:191']])['email']));
        if (User::where('email', $email)->whereNotNull('email_verified_at')->exists()) {
            $this->codes->send($email, 'reset', $request->ip(), app()->getLocale());
        }

        return response()->json(['status' => 'code_sent'], 202);
    }

    /** POST /auth/password/reset — sets a new password and signs out every device. */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'], 'code' => ['required', 'digits:6'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $this->codes->verify($email, 'reset', $data['code']);
        $user = User::where('email', $email)->firstOrFail();
        DB::transaction(function () use ($user, $data) {
            $user->forceFill(['password' => Hash::make($data['password'])])->save();
            $user->tokens()->delete();
            DB::table('devices')->where('user_id', $user->id)->update(['token_id' => null, 'revoked_at' => now()]);
        });
        $this->audit->record('auth.password_reset', $user, null, null, [], $user->id);

        return response()->json(['status' => 'password_changed']);
    }

    /**
     * POST /me/credentials — an account that signed up by phone (or wants new details) sets a username, e-mail and
     * password. A changed e-mail must be confirmed with the e-mailed code (POST /me/credentials/verify) before it can
     * be used to sign in. Changing an existing password asks for the current one.
     */
    public function setCredentials(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[A-Za-z0-9_.]+$/'],
            'email' => ['required', 'email:rfc', 'max:191'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'current_password' => [$user->password ? 'required' : 'nullable', 'string', 'max:200'],
        ]);
        if ($user->password && ! Hash::check((string) ($data['current_password'] ?? ''), $user->password)) {
            throw DomainError::make('auth.bad_credentials', 422);
        }
        $email = mb_strtolower(trim($data['email']));
        $username = mb_strtolower($data['username']);
        $emailChanged = $email !== $user->email || ! $user->email_verified_at;

        DB::transaction(function () use ($user, $email, $username, $data, $emailChanged) {
            $other = fn (string $col, string $v) => User::where($col, $v)->where('id', '!=', $user->id)->lockForUpdate()->first();
            $byEmail = $other('email', $email);
            if ($byEmail && $byEmail->email_verified_at) {
                throw DomainError::make('auth.email_taken', 422);
            }
            if ($other('username', $username)) {
                throw DomainError::make('auth.username_taken', 422);
            }
            // An abandoned, never-confirmed sign-up must not block a real owner of the address.
            $byEmail?->forceFill(['email' => null, 'username' => null])->save();
            $user->forceFill([
                'username' => $username, 'email' => $email, 'password' => Hash::make($data['password']),
                'email_verified_at' => $emailChanged ? null : $user->email_verified_at,
            ])->save();
        });
        $this->audit->record('auth.credentials_set', $user, null, null, ['email_changed' => $emailChanged], $user->id);
        if ($emailChanged) {
            $this->codes->send($email, 'register', $request->ip(), app()->getLocale());

            return response()->json(['status' => 'code_sent', 'email' => $email], 202);
        }

        return response()->json(['status' => 'saved', 'user' => new MeResource($user->fresh())]);
    }

    /** POST /me/credentials/verify — confirms the e-mail set above. */
    public function verifyCredentials(Request $request): JsonResponse
    {
        $user = $request->user();
        $code = $request->validate(['code' => ['required', 'digits:6']])['code'];
        if (! $user->email || $user->email_verified_at) {
            return response()->json(['status' => 'saved', 'user' => new MeResource($user)]);
        }
        $this->codes->verify($user->email, 'register', $code);
        $user->forceFill(['email_verified_at' => now()])->save();

        return response()->json(['status' => 'saved', 'user' => new MeResource($user->fresh())]);
    }
}
