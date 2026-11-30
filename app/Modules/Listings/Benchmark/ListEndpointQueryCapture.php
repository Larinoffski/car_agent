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

    /**
     * @param  array<string, scalar>  $query
     *
     * @throws RuntimeException when the request runs no query that targets `listings`, or more than one: the one to explain is then not known
     */
    public function capture(string $uri, array $query): string
    {
        $request = Request::create($uri, 'GET', $query, server: ['HTTP_ACCEPT' => 'application/json']);
        $log = $this->db->connection()->pretend(function () use ($request): void {
            $this->kernel->handle($request);
        });

        // Middleware or a limiter on the database cache store may run queries of their own before the controller does.
        $candidates = array_values(array_filter(
            array_column($log, 'query'),
            static fn (string $sql): bool => preg_match('/\bfrom\s+"listings"/i', $sql) === 1,
        ));

        if (count($candidates) === 0) {
            throw new RuntimeException("The request {$uri} ran no query that targets listings (rejected parameters?): ".json_encode($query));
        }

        if (count($candidates) > 1) {
            throw new RuntimeException("The request {$uri} ran more than one query that targets listings, so the one to explain is not known: ".json_encode($query));
        }

        return $candidates[0];
    }
}
