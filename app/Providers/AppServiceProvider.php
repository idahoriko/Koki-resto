<?php

namespace App\Providers;

use App\Models\User;
use App\Odoo\FakeOdooGateway;
use App\Odoo\Json2OdooGateway;
use App\Odoo\JsonRpcOdooGateway;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Gate;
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
            'json2' => new Json2OdooGateway(config('odoo')),
            'jsonrpc' => new JsonRpcOdooGateway(config('odoo')),
            default => new FakeOdooGateway,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Back office roles that may approve or reject held inputs.
        Gate::define('decide-submissions', fn (User $user) => in_array($user->role, ['back_office', 'admin'], true));
        //
    }
}
