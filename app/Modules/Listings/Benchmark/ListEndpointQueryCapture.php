<?php

namespace App\Modules\Listings\Benchmark;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The SQL that a request to the listings API runs, taken from the controller itself: the request goes through the
 * HTTP kernel with the connection in pretend mode, so the queries are recorded and not executed. The log of a pretended
 * connection holds the bindings already substituted, so the SQL it returns can be run as it is.
 */
class ListEndpointQueryCapture
{
    public function __construct(private readonly Kernel $kernel, private readonly DatabaseManager $db) {}

    /** @param array<string, scalar> $query The first query the endpoint runs is the one that is returned. */
    public function capture(string $uri, array $query): string
    {
        $request = Request::create($uri, 'GET', $query, server: ['HTTP_ACCEPT' => 'application/json']);
        $log = $this->db->connection()->pretend(function () use ($request): void {
            $this->kernel->handle($request);
        });

        $first = $log[0] ?? null;
        if ($first === null) {
            throw new RuntimeException("The request {$uri} ran no query (rejected parameters?): ".json_encode($query));
        }

        return $first['query'];
    }
}
