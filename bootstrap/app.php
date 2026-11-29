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
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // nginx is the only peer of the app (ADR 0019) and sits in a private network, so only private ranges
        // may set forwarded headers, and only the two nginx overwrites: client address and scheme.
        // Host, port and prefix from a client would otherwise reach url() and redirects.
        $middleware->trustProxies(
            at: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every /api response and every /graphql response is JSON, errors included, whatever the Accept header says (ADR 0038).
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e): bool => $request->is('api/*', 'graphql') || $request->expectsJson(),
        );
    })->create()
    // Configuration comes from the container environment; there is no dotenv file (ADR 0004).
    // Pointing the loader at an empty file avoids a failed read on every start.
    ->useEnvironmentPath('/dev')
    ->loadEnvironmentFrom('null');
