<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\AuthenticateOwner;
use App\Actions\CreateStore;
use App\Contracts\AuditLogger;
use App\Contracts\Authenticator;
use App\Contracts\StoreProvisioner;
use App\Services\AuditLoggerService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AuditLogger::class, AuditLoggerService::class);
        $this->app->bind(Authenticator::class, AuthenticateOwner::class);
        $this->app->bind(StoreProvisioner::class, CreateStore::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
