<?php

use App\Http\Middleware\AuthenticateAdminCookie;
use App\Http\Middleware\RequireAdminOrigin;
use App\Http\Middleware\RequireSuperAdmin;
use App\Http\Middleware\RequireTenantPermission;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [AuthenticateAdminCookie::class]);
        $middleware->prependToPriorityList(\Illuminate\Auth\Middleware\Authenticate::class, AuthenticateAdminCookie::class);
        $middleware->alias([
            'permission' => RequireTenantPermission::class,
            'admin.origin' => RequireAdminOrigin::class,
            'super-admin' => RequireSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->create();
