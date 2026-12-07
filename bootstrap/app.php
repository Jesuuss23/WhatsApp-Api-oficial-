<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\EnsureUserIsActive::class,
            \App\Http\Middleware\EnsureDeviceIsAllowed::class,
            \App\Http\Middleware\EnsureTwoFactorIsSetUp::class,
        ]);

        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Los webhooks externos se autentican con su propia firma, no con CSRF.
        $middleware->validateCsrfTokens(except: [
            'webhook/*',
        ]);

        $middleware->alias([
            'meta.signature' => \App\Http\Middleware\VerifyMetaSignature::class,
            'api.client' => \App\Http\Middleware\AuthenticateApiClient::class,
            'conversation.visible' => \App\Http\Middleware\EnsureConversationVisible::class,
        ]);

        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : explode(',', $proxies));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Registro propio de errores (Sistema → Errores) con alerta al administrador.
        $exceptions->reportable(function (\Throwable $e) {
            app(\App\Services\System\ErrorReporter::class)->capture($e);
        });

        // Sentry, solo si se configura SENTRY_LARAVEL_DSN.
        if (env('SENTRY_LARAVEL_DSN')) {
            \Sentry\Laravel\Integration::handles($exceptions);
        }

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
