<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: [
            'voxbay-call/*',
        ]);
        
        $middleware->alias([
            'custom.auth' => \App\Http\Middleware\AuthMiddleware::class,
            'account.active' => \App\Http\Middleware\RejectBlockedAccount::class,
            'telecaller.tracking' => \App\Http\Middleware\TelecallerTrackingMiddleware::class,
            'super.admin' => \App\Http\Middleware\SuperAdminMiddleware::class,
            'sales.crm.key' => \App\Http\Middleware\SalesCrmApiKey::class,
            'absolute.a.plus.key' => \App\Http\Middleware\AbsoluteAPlusApiKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthenticationException $exception, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            return redirect()->guest(route('login'));
        });
    })->create();
