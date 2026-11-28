<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // nginx is the only peer of the app (ADR 0019) and sits in a private network, so only private ranges
        // may set X-Forwarded-*. Anything else reaching the app directly is not trusted.
        $middleware->trustProxies(at: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create()
    // Configuration comes from the container environment; there is no dotenv file (ADR 0004).
    // Pointing the loader at an empty file avoids a failed read on every start.
    ->useEnvironmentPath('/dev')
    ->loadEnvironmentFrom('null');
