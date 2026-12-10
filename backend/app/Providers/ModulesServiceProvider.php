<?php

namespace App\Providers;

use App\Modules\Identity\Services\Sms\LogSmsSender;
use App\Modules\Identity\Services\Sms\SmsSender;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Support\ServiceProvider;

/**
 * Registers each domain module's migrations and routes.
 * Modules live in app/Modules/<Module>; see docs/ARCHITECTURE.md §4.
 */
class ModulesServiceProvider extends ServiceProvider
{
    public const MODULES = [
        'Shared', 'Settings', 'Audit', 'Identity', 'Tenancy', 'Access', 'Workers', 'Verification', 'RetailNetwork',
    ];

    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->bind(
            SmsSender::class,
            fn () => match (config('rafgo.sms.driver')) {
                default => new LogSmsSender,
            }
        );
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
