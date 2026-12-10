<?php

use App\Http\Middleware\EnsureTenantSelected;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant' => EnsureTenantSelected::class,
        ]);

        $middleware->web(append: [EnsureTenantSelected::class]);

        // The webhook of Telegram (spec §15.7) comes without a session and
        // without the CSRF token — the secret of the header protects it.
        $middleware->validateCsrfTokens(except: [
            'telegram/webhook',
        ]);

        // The active workspace must be known before the route bindings,
        // otherwise `{order}` of another workspace resolves (spec §3,
        // criterion 11.7).
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EnsureTenantSelected::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
