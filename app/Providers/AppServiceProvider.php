<?php

namespace App\Providers;

use App\Models\User;
use App\Odoo\FakeOdooGateway;
use App\Odoo\Json2OdooGateway;
use App\Odoo\JsonRpcOdooGateway;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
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

        // An Odoo administrator, only for the one-off master data import (odoo:impor-data-induk). The integration user
        // the app runs as may not create products; this key exists for the import and is revoked afterwards.
        $this->app->singleton('odoo.admin', fn () => match (config('odoo.driver')) {
            'json2' => new Json2OdooGateway([...config('odoo'), 'api_key' => config('odoo.admin_api_key')]),
            default => $this->app->make(OdooGateway::class),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Back office roles that may approve or reject held inputs.
        Gate::define('decide-submissions', fn (User $user) => in_array($user->role, ['back_office', 'admin'], true));
        // Station per POS category, menu sync, QR stickers. The menu itself is managed in Odoo.
        Gate::define('manage-menu', fn (User $user) => in_array($user->role, ['back_office', 'admin'], true));

        // Who may register outlet devices and keep the staff list and PINs.
        Gate::define('manage-outlet-access', fn (User $user) => in_array($user->role, ['back_office', 'admin'], true));

        // Guests share the restaurant's Wi-Fi (one address), so limits count per table and per order, not per address.
        RateLimiter::for('guest-order', fn (Request $request) => Limit::perMinute(10)->by($request->ip().'|'.$request->route('code')));
        RateLimiter::for('guest-order-status', fn (Request $request) => Limit::perMinute(30)->by($request->ip().'|'.$request->route('ref')));
    }
}
