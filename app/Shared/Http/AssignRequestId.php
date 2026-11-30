<?php

namespace App\Shared\Http;

use App\Shared\Llm\LlmTraceContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The request id of `/api/*` and `/graphql` (ADR 0064): a well-formed `X-Request-Id` of the client, or a new UUID. It is
 * put in the log context (every log line of the request carries `request_id`), in the trace context (every `llm_calls`
 * row of the request carries it) and in the response header. Other routes are left alone.
 *
 * A client value is taken only when it is 1 to 64 characters of letters, digits, dot, underscore and hyphen: the id
 * is written to logs and to a header, so it must not hold a newline or markup, and it must stay short.
 */
final class AssignRequestId
{
    public const string HEADER = 'X-Request-Id';

    public const string CONTEXT_KEY = 'request_id';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/*', 'graphql')) {
            return $next($request);
        }

        $sent = $request->header(self::HEADER);
        $id = is_string($sent) && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $sent) === 1 ? $sent : Str::uuid()->toString();

        Context::add(self::CONTEXT_KEY, $id);
        app(LlmTraceContext::class)->requestId = $id;

        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        return $response;
    }
}
