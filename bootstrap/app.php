<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureApplicationInstalled;
use App\Http\Middleware\EnsureApplicationNotInstalled;
use App\Http\Middleware\EnsureRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trusted proxy IPs are configured via config/trustedproxy.php (TRUSTED_PROXIES, default "*").
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );
        $middleware->redirectGuestsTo(fn (Request $request): string => route('login', $request->is('admin/*', 'driver', 'driver/*', 'user', 'user/*')
            ? ['next' => $request->getRequestUri()]
            : []));
        $middleware->append(AddSecurityHeaders::class);
        $middleware->web(append: [EnsureApplicationInstalled::class]);
        $middleware->api(append: [EnsureApplicationInstalled::class]);
        $middleware->alias([
            'account.active' => EnsureActiveAccount::class,
            'role' => EnsureRole::class,
            'setup.installed' => EnsureApplicationInstalled::class,
            'setup.pending' => EnsureApplicationNotInstalled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
