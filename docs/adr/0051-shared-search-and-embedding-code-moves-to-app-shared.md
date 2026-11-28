# 0051. The embedding hash, batch embedding step, ranked PostgreSQL search, tsquery builder and metrics move to app/Shared

## Status

Accepted

## Date

2026-11-27

## Context

The Knowledge module needs what the Listings module already has: a content hash over model and text, the embed-outside-the-lock step, a full-text list, a vector list and the Reciprocal Rank Fusion statement over a table, the tsquery builder, equality filters, the unsafe-text rule of the search requests, and the retrieval metrics. ADR 0036 lets a module refer to another module's model but not to its HTTP layer, and says nothing about other classes.

## Decision

- Moved to `app/Shared` as new classes, in own commits before the feature: `Embedding\EmbeddingHash`, `Embedding\BatchEmbedding`, `Embedding\QueryVector`, `Search\FullTextQuery` and `FullTextParser`, `Search\EqualityFilters`, `Search\PostgresRankedSearch` with `Search\SearchSource`, `Retrieval\RetrievalMetrics`, `Http\RejectsUnsafeText`.
- `PostgresRankedSearch` builds the three statements (full-text, vector, hybrid) for a `SearchSource` (table, key, tsvector column, vector collection, optional joins, aliased `t`) and takes the filters as an SQL fragment. Each module binds it with its own depth and constant: `search.hybrid.*` for listings, `knowledge.retrieval.*` for chunks. The listing statements are equivalent to those before the move (the table is aliased `t`; the listing tests pass unchanged and `make retrieval-eval` prints the committed numbers); the vector list is new and used by chunks only, because filtering chunks by dealer and topic needs a join that `VectorStore::nearest` cannot express.
- Existing classes keep their names, constructor types and files as thin wrappers (`ListingQueryVector`, `Listings\Search\FullTextQuery`, `Listings\Retrieval\RetrievalMetrics` extend the shared class), because renames and deletions are reserved for the developer. `ListingHybridSearch` and `ListingFullTextSearch` now take the shared search.
- Left separate on purpose: the golden set loaders and relevance rules (different rule shapes), the evaluation commands (different tables, k and extra columns), `SearchMode` and `RetrievalMode` (three words each, documented per module), `EmbeddingBatchResult` and `IndexResult` (different counts: chunks have a reused count and documents a refreshed one), `ListingSearchFilters` (the active-listing rule and its columns), and the job structure of `EmbedListings` against `DocumentIndexer` (the same three steps over different rows and locks).

## Alternatives considered

- Knowledge calls the Listings classes: no new files, but the module depends on another module's internals.
- Copy the code: fastest, and two hybrid statements that drift apart.
- One generic "embedding backfill" class for both: the steps are the same, the rows, locks and what a replacement means are not.

## Consequences

`Listings\Search\FullTextParser` is no longer used by any code (the shared enum replaced it) and stays as an unused file until the developer deletes it. `ListingQueryVector` and the listing `FullTextQuery` are empty subclasses. `PostgresRankedSearch` is PostgreSQL-specific, so vector and hybrid retrieval over chunks, unlike the listing vector mode, refuse to run under another `VECTOR_STORE` (ADR 0045); full-text retrieval does not.
