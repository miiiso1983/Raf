<?php

namespace App\Modules\Access\Console;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Bootstraps platform staff (e.g. the first super admin) from the server console.
 * There is deliberately no API for this: platform roles are granted by someone with shell access, and each grant is audited.
 */
class GrantPlatformStaff extends Command
{
    protected $signature = 'rafgo:staff:grant {phone : Iraqi mobile number} {role : platform role key, e.g. super_admin} {--revoke : Remove the role instead}';

    protected $description = 'Grant or revoke a platform staff role for an existing user';

    public function handle(AuditLogger $audit): int
    {
        $phone = Phone::normalize((string) $this->argument('phone'));
        $user = $phone ? User::where('phone_e164', $phone)->first() : null;
        if (! $user) {
            $this->error('No user with that phone. The person must sign in once with OTP first.');

            return self::FAILURE;
        }
        $roleId = DB::table('roles')->whereNull('organization_id')->where(['scope_type' => 'platform', 'key' => $this->argument('role')])->value('id');
        if (! $roleId) {
            $this->error('Unknown platform role. Known: '.DB::table('roles')->where('scope_type', 'platform')->pluck('key')->implode(', '));

            return self::FAILURE;
        }
        if ($this->option('revoke')) {
            DB::table('platform_staff_roles')->where(['user_id' => $user->id, 'role_id' => $roleId])->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $user->tokens()->where('abilities', 'like', '%admin%')->delete();
            $audit->record('platform.staff_revoked', $user, null, ['role' => $this->argument('role')], actorType: 'system');
        } else {
            $active = DB::table('platform_staff_roles')->where(['user_id' => $user->id, 'role_id' => $roleId])->whereNull('revoked_at')->exists();
            if (! $active) {
                DB::table('platform_staff_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'granted_at' => now()]);
                $audit->record('platform.staff_granted', $user, null, ['role' => $this->argument('role')], actorType: 'system');
            }
        }
        $this->info('Done. The user must enable two-step verification at first admin sign-in.');

        return self::SUCCESS;
    }
}
