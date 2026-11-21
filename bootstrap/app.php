<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetTenantFromUser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // On the server the app runs behind Traefik on a private Docker network. Trust forwarded
        // headers only from private addresses, so links and secure cookies follow the real HTTPS host.
        $middleware->trustProxies(at: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);

        $middleware->web(append: [
            SetTenantFromUser::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Tenant must be in context before route model binding, or scoped models never resolve.
        $middleware->prependToPriorityList(SubstituteBindings::class, SetTenantFromUser::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
