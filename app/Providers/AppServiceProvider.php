<?php

namespace App\Providers;

use App\Odoo\FakeOdooGateway;
use App\Odoo\JsonRpcOdooGateway;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentTenant::class);

        $this->app->singleton(OdooGateway::class, fn () => match (config('odoo.driver')) {
            'jsonrpc' => new JsonRpcOdooGateway(config('odoo')),
            default => new FakeOdooGateway,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
