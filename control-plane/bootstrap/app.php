<?php

use App\Http\Middleware\EnsureControlPlaneAuthorized;
use App\Services\Auth\ControlPlaneAuthorizer;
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
        $middleware->encryptCookies(except: [
            ControlPlaneAuthorizer::DEFAULT_COOKIE_NAME,
        ]);

        $middleware->alias([
            'control-plane.auth' => EnsureControlPlaneAuthorized::class,
        ]);

        $trustedProxiesRaw = env('TRUSTED_PROXIES');
        if (is_string($trustedProxiesRaw) && trim($trustedProxiesRaw) !== '') {
            $trimmed = trim($trustedProxiesRaw);
            $at = $trimmed === '*'
                ? '*'
                : array_values(array_filter(array_map('trim', explode(',', $trimmed))));
            if ($at !== []) {
                $middleware->trustProxies(at: $at);
            }
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
