<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets one GraphQL operation through, as JSON or in the query string. A list of operations (a batch) would run many
 * searches for the one request the rate limit counts, and a multipart body carries file uploads, which the schema does not take.
 */
class SingleJsonGraphQLOperation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (str_starts_with((string) $request->header('Content-Type'), 'multipart/')) {
            return $this->refuse('The endpoint reads JSON only.', 415);
        }

        $body = $request->isJson() ? json_decode($request->getContent(), true) : null;

        if (is_array($body) && $body !== [] && array_is_list($body)) {
            return $this->refuse('Batched queries are not supported: send one operation per request.', 400);
        }

        $response = $next($request);
        assert($response instanceof Response);

        return $response;
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['errors' => [['message' => $message]]], $status);
    }
}
