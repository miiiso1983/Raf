<?php

namespace App\Modules\Access\Console;

use App\Modules\Notifications\Services\FcmPushSender;
use Illuminate\Console\Command;

/** ADR-067: says whether Firebase push is configured and can sign in, without sending anything or printing secrets. */
class PushCheck extends Command
{
    protected $signature = 'rafgo:push:check';

    protected $description = 'Check that Firebase push is configured and its service account can sign in';

    public function handle(): int
    {
        $fcm = FcmPushSender::fromConfig();
        if (! $fcm) {
            $this->warn('Firebase push: NOT CONFIGURED (pushes are only logged).');

            return self::FAILURE;
        }
        $this->info('Firebase push: configured for project '.$fcm->projectId());
        try {
            $fcm->signIn();
            $this->info('Service account sign-in: OK');
        } catch (\Throwable $e) {
            $this->error('Service account sign-in: FAILED ('.class_basename($e).')');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
