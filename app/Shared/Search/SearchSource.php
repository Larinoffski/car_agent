<?php

namespace App\Shared\Search;

/**
 * What PostgresRankedSearch searches: a table with a tsvector column and, for the vector and hybrid lists, the
 * pgvector collection of config/vector.php whose column holds the embedding. The table is aliased `t` in the
 * queries; $joins may add tables to the FROM clause (they can be referred to by their own aliases in the filters).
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
