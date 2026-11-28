<?php

namespace App\Shared\Search;

/**
 * What PostgresRankedSearch searches: a table with a tsvector column and, for the vector and hybrid lists, the
 * pgvector collection of config/vector.php whose column holds the embedding. The table is aliased `t` in the
 * queries; $joins may add tables to the FROM clause (they can be referred to by their own aliases in the filters).
 *
 * Every field except the filters' values is put into the SQL as it is. `$joins` in particular must be a constant
 * written in code, never built from input, a request or a model's output (an LLM tool call included); the table
 * and column names are code constants too.
 */
final readonly class SearchSource
{
    public function __construct(
        public string $table,
        public string $key,
        public string $searchVector,
        public string $collection,
        public string $joins = '',
    ) {}
}
