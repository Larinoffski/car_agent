<?php

namespace Tests\Evals\Support;

/**
 * The ids of the records an eval case may name: listings and documents by the short names of EvalWorldSeeder.
 */
final readonly class EvalWorld
{
    /**
     * @param  array<string, int>  $listings  Name => listing id.
     * @param  array<string, int>  $documents  Name => document id.
     */
    public function __construct(public array $listings, public array $documents) {}
}
