<?php

use App\Modules\Agent\Conversation\ConversationCostLimitReached;
use App\Shared\Http\AssignRequestId;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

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

        // The request id of /api/* and /graphql, first so that everything after it logs with it (ADR 0064).
        $middleware->prepend(AssignRequestId::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // An expected 403 (ADR 0066), not a fault of the application: it is answered and not written to the log as an error.
        $exceptions->dontReport(ConversationCostLimitReached::class);

        // Every /api response and every /graphql response is JSON, errors included, whatever the Accept header says (ADR 0038).
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e): bool => $request->is('api/*', 'graphql') || $request->expectsJson(),
        );

        // An exception that left the middleware pipeline is rendered outside it; the header is still wanted on that response.
        $exceptions->respond(function (Response $response) {
            $id = Context::get(AssignRequestId::CONTEXT_KEY);
            if (is_string($id) && ! $response->headers->has(AssignRequestId::HEADER)) {
                $response->headers->set(AssignRequestId::HEADER, $id);
            }

            return $response;
        });
    })->create()
    // Configuration comes from the container environment; there is no dotenv file (ADR 0004).
    // Pointing the loader at an empty file avoids a failed read on every start.
    ->useEnvironmentPath('/dev')
    ->loadEnvironmentFrom('null');
