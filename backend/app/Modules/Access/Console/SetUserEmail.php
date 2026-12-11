<?php

namespace App\Modules\Access\Console;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Support\Phone;
use Illuminate\Console\Command;

/**
 * Sets the sign-in e-mail of an existing user from the server console (owner request, ADR-065).
 * The e-mail is marked confirmed; the person then sets a password with "forgot password", which mails a code to it.
 */
class SetUserEmail extends Command
{
    protected $signature = 'rafgo:user:set-email {phone : Iraqi mobile number} {email : new sign-in e-mail}';

    protected $description = 'Set the confirmed sign-in e-mail of an existing user';

    public function handle(AuditLogger $audit): int
    {
        $phone = Phone::normalize((string) $this->argument('phone'));
        $user = $phone ? User::where('phone_e164', $phone)->first() : null;
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (! $user) {
            $this->error('No user with that phone.');

            return self::FAILURE;
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Not a valid e-mail address.');

            return self::FAILURE;
        }
        if (User::where('email', $email)->where('id', '!=', $user->id)->exists()) {
            $this->error('Another account already uses that e-mail.');

            return self::FAILURE;
        }
        $old = $user->email;
        $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
        $audit->record('user.email_set_by_operator', $user, ['email' => $old], ['email' => $email], actorType: 'system');
        $this->info('Done. Sign in with "forgot password" to set a password for this e-mail.');

        return self::SUCCESS;
    }
}
