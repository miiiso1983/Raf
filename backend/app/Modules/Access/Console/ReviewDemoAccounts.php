<?php

namespace App\Modules\Access\Console;

use App\Models\User;
use App\Modules\Identity\Services\SessionIssuer;
use App\Modules\Identity\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * ADR-068: the two accounts that App Store and Google Play reviewers sign in with.
 * A verified demo worker with demo tasks nearby, and a verified demo company whose owner has a task waiting for approval.
 * Everything goes through the real API; demo companies and demo workers never see real ones. Safe to run again:
 * it tops up future tasks and the pending approval, and keeps passwords unless --new-passwords is given.
 */
class ReviewDemoAccounts extends Command
{
    protected $signature = 'rafgo:review-demo {--new-passwords : Set fresh passwords and print them}';

    protected $description = 'Create or refresh the store-review demo accounts';

    private const LAT = 33.3120;

    private const LNG = 44.4200;

    /** @var array<string, string> */
    private array $tokens = [];

    public function handle(): int
    {
        $passwords = [];
        $worker = $this->user('review_worker', 'review.worker@rafgo.app', '07700000901', 'مراجع (عامل)', 'promoter', $passwords);
        $owner = $this->user('review_company', 'review.company@rafgo.app', '07700000902', 'مراجع (شركة)', 'company', $passwords);
        $manager = $this->user('review_manager', 'review.manager@rafgo.app', '07700000903', 'مدير عمليات تجريبي', 'company', $passwords);

        // Worker profile, verified, flagged demo.
        if (! DB::table('worker_profiles')->where('user_id', $worker->id)->exists()) {
            $this->call2($worker, 'PUT', '/me/worker-profile', [
                'first_name' => 'مراجع', 'father_name' => 'تجريبي', 'grandfather_name' => 'رف', 'family_name' => 'كو',
                'birth_date' => now()->subYears(28)->toDateString(), 'governorate_code' => 'BGD',
                'home_location' => ['lat' => self::LAT + 0.002, 'lng' => self::LNG + 0.002], 'transport_mode' => 'car', 'experience_years' => 3,
                'skills' => ['shelf_merchandising', 'promotion'],
            ]);
        }
        DB::table('worker_profiles')->where('user_id', $worker->id)->update(['verification_status' => 'verified', 'is_demo' => true, 'is_accepting' => true]);

        // Company, verified, flagged demo, with a branch.
        $orgId = DB::table('organizations')->where(['created_by_user_id' => $owner->id, 'is_demo' => true])->value('id')
            ?? DB::table('organizations')->where('created_by_user_id', $owner->id)->value('id');
        if (! $orgId) {
            $org = $this->call2($owner, 'POST', '/organizations', [
                'type' => 'fmcg_company', 'legal_name' => 'شركة رف كو التجريبية', 'trade_name' => ['ar' => 'شركة تجريبية للمراجعة', 'en' => 'Review Demo Co'],
                'registration_number' => 'DEMO-0001', 'address' => 'بغداد، الكرادة', 'governorate_code' => 'BGD',
            ]);
            $orgId = DB::table('organizations')->where('ulid', $org['id'])->value('id');
        }
        DB::table('organizations')->where('id', $orgId)->update(['verification_status' => 'verified', 'verified_at' => now(), 'is_demo' => true]);
        $org = DB::table('organizations')->where('id', $orgId)->value('ulid');
        $ctx = "org:$org";
        if (! DB::table('branches')->where('organization_id', $orgId)->exists()) {
            $this->call2($owner, 'POST', "/organizations/$org/branches", ['name' => ['ar' => 'فرع الكرادة'], 'location' => ['lat' => self::LAT, 'lng' => self::LNG], 'governorate_code' => 'BGD', 'address' => 'الكرادة داخل'], $ctx);
        }

        // Operations manager who sends big tasks for the owner's approval.
        $mId = DB::table('organization_memberships')->where(['organization_id' => $orgId, 'user_id' => $manager->id])->value('id');
        if (! $mId) {
            $mId = DB::table('organization_memberships')->insertGetId(['ulid' => (string) Str::ulid(), 'organization_id' => $orgId, 'user_id' => $manager->id,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('membership_roles')->insert(['membership_id' => $mId, 'scope_type' => 'organization', 'scope_id' => null, 'granted_at' => now(),
                'role_id' => DB::table('roles')->whereNull('organization_id')->where(['scope_type' => 'organization', 'key' => 'regional_manager'])->value('id')]);
        }
        if (! DB::table('approval_workflows')->where('organization_id', $orgId)->exists()) {
            $this->call2($owner, 'POST', "/organizations/$org/approval-workflows", [
                'name' => 'مهام كبيرة', 'conditions' => ['min_amount_iqd' => 300000],
                'steps' => [['mode' => 'any', 'roles' => ['company_owner'], 'expiry_hours' => 720]],
            ], $ctx);
        }

        // Tasks the demo worker sees nearby: keep three open ones in the future.
        $open = DB::table('tasks')->where(['organization_id' => $orgId, 'posting_status' => 'published'])->where('starts_at', '>', now()->addDays(2))->count();
        $titles = ['ترتيب رفوف المشروبات', 'تجربة منتج في السوق', 'جرد رفوف الألبان'];
        for ($i = $open; $i < 3; $i++) {
            $day = now()->addDays(7 + 7 * $i)->setTime(9, 0);
            $t = $this->call2($owner, 'POST', "/organizations/$org/tasks", [
                'title' => $titles[$i], 'service_type' => $i === 1 ? 'promotion' : 'shelf_merchandising', 'address' => 'الكرادة داخل',
                'location' => ['lat' => self::LAT + 0.001 * $i, 'lng' => self::LNG], 'governorate_code' => 'BGD',
                'starts_at' => $day->toIso8601String(), 'ends_at' => $day->copy()->addHours(4)->toIso8601String(),
                'required_workers' => 2, 'pay_per_worker_iqd' => 25000, 'assignment_method' => 'instant', 'payment_term' => 'end_of_day',
            ], $ctx);
            $this->call2($owner, 'POST', "/organizations/$org/tasks/{$t['id']}/publish", [], $ctx);
        }

        // One request waiting on the owner's approvals screen.
        if (! DB::table('approval_requests')->where(['organization_id' => $orgId, 'status' => 'pending'])->exists()) {
            $day = now()->addDays(30)->setTime(10, 0);
            $t = $this->call2($manager, 'POST', "/organizations/$org/tasks", [
                'title' => 'حملة ترويج نهاية الشهر', 'service_type' => 'promotion', 'address' => 'الكرادة داخل',
                'location' => ['lat' => self::LAT, 'lng' => self::LNG], 'governorate_code' => 'BGD',
                'starts_at' => $day->toIso8601String(), 'ends_at' => $day->copy()->addHours(6)->toIso8601String(),
                'required_workers' => 10, 'pay_per_worker_iqd' => 40000, 'assignment_method' => 'instant', 'payment_term' => 'end_of_day',
            ], $ctx);
            $this->call2($manager, 'POST', "/organizations/$org/tasks/{$t['id']}/publish", [], $ctx);
        }

        // One conversation in the worker's messages, so reviewers can see reporting and blocking.
        $wUlid = DB::table('worker_profiles')->where('user_id', $worker->id)->value('ulid');
        if (! DB::table('conversations')->where(['type' => 'direct', 'organization_id' => $orgId])->whereNotNull('last_message_at')->exists()) {
            // Set directly: the API only accepts favorites who have already worked together, and the demo worker has not.
            DB::table('favorite_workers')->insertOrIgnore(['organization_id' => $orgId, 'worker_profile_id' => DB::table('worker_profiles')->where('user_id', $worker->id)->value('id'), 'added_by' => $owner->id, 'created_at' => now()]);
            $this->call2($owner, 'POST', '/conversations', ['type' => 'direct', 'worker_id' => $wUlid, 'body' => 'مرحباً، لدينا مهام جديدة هذا الأسبوع في الكرادة. هل أنت متاح؟'], $ctx);
        }

        // The setup sessions are not left behind.
        $setup = DB::table('devices')->where('device_uid_hash', hash('sha256', 'review-demo-setup'));
        DB::table('personal_access_tokens')->whereIn('id', (clone $setup)->pluck('token_id')->filter())->delete();
        $setup->delete();

        $this->info('Review demo ready: company '.$org.', open demo tasks: '.DB::table('tasks')->where(['organization_id' => $orgId, 'posting_status' => 'published'])->where('starts_at', '>', now())->count()
            .', pending approvals: '.DB::table('approval_requests')->where(['organization_id' => $orgId, 'status' => 'pending'])->count());
        foreach ($passwords as $u => $p) {
            $this->line("PASSWORD $u $p");
        }

        return self::SUCCESS;
    }

    /** @param array<string, string> $passwords */
    private function user(string $username, string $email, string $phone, string $name, string $type, array &$passwords): User
    {
        $phoneE164 = Phone::normalize($phone);
        $u = User::where('username', $username)->first() ?? User::where('phone_e164', $phoneE164)->first() ?? new User(['phone_e164' => $phoneE164]);
        $fresh = ! $u->exists || ! $u->password || $this->option('new-passwords');
        $u->forceFill(['username' => $username, 'email' => $email, 'email_verified_at' => $u->email_verified_at ?? now(), 'phone_verified_at' => $u->phone_verified_at ?? now(),
            'full_name_ar' => $name, 'locale' => 'ar', 'signup_type' => $type]);
        if ($fresh) {
            $passwords[$username] = 'Rafko-'.Str::password(10, symbols: false);
            $u->forceFill(['password' => Hash::make($passwords[$username])]);
        }
        $u->save();

        return $u;
    }

    /** One call through the real API (validation, permissions, audit) as that user. */
    private function call2(User $user, string $method, string $path, array $body, ?string $context = null): array
    {
        $this->tokens[$user->id] ??= app(SessionIssuer::class)->issue($user, ['device_uid' => 'review-demo-setup', 'platform' => 'web']);
        $req = Request::create('/api/v1'.$path, $method, [], [], [], array_filter([
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$user->id], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(), 'HTTP_X_RAFGO_CONTEXT' => $context, 'REMOTE_ADDR' => '127.0.0.1',
        ]), json_encode($body));
        app('auth')->forgetGuards();
        $res = app(Kernel::class)->handle($req);
        if ($res->getStatusCode() >= 300) {
            throw new \RuntimeException("$method $path → {$res->getStatusCode()}: ".substr((string) $res->getContent(), 0, 500));
        }

        return json_decode((string) $res->getContent(), true) ?? [];
    }
}
