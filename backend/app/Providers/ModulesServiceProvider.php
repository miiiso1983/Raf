<?php

namespace App\Providers;

use App\Modules\Identity\Services\Sms\InfobipSmsSender;
use App\Modules\Identity\Services\Sms\LogSmsSender;
use App\Modules\Identity\Services\Sms\SmsSender;
use App\Modules\Notifications\Services\FcmPushSender;
use App\Modules\Notifications\Services\LogPushSender;
use App\Modules\Notifications\Services\PushSender;
use App\Modules\Shared\Support\Memo;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Support\ServiceProvider;

/**
 * Registers each domain module's migrations and routes.
 * Modules live in app/Modules/<Module>; see docs/ARCHITECTURE.md §4.
 */
class ModulesServiceProvider extends ServiceProvider
{
    public const MODULES = [
        'Shared', 'Settings', 'Audit', 'Identity', 'Tenancy', 'Access', 'Workers', 'Verification', 'RetailNetwork', 'Marketplace', 'Notifications', 'FieldOps', 'Finance', 'Enterprise', 'Trust', 'Academy', 'Messaging', 'Growth',
    ];

    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(Memo::class);
        $this->app->bind(
            SmsSender::class,
            fn ($app) => match (config('rafgo.sms.driver')) {
                'infobip' => $app->make(InfobipSmsSender::class),
                default => new LogSmsSender,
            }
        );
        // Push channel: FCM adapter arrives with release signing (Phase 7); until then deliveries are logged.
        // ADR-067: Firebase when its service account is configured, otherwise pushes are only logged.
        $this->app->bind(PushSender::class, fn () => FcmPushSender::fromConfig() ?? new LogPushSender);
    }

    public function boot(): void
    {
        foreach (self::MODULES as $module) {
            $migrations = app_path("Modules/{$module}/Database/Migrations");
            if (is_dir($migrations)) {
                $this->loadMigrationsFrom($migrations);
            }
        }
    }
}
