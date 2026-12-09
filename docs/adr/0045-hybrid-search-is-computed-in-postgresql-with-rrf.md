# 0045. Hybrid search is computed in PostgreSQL, in one statement, with Reciprocal Rank Fusion

## Status

Accepted

## Date

2026-11-27

## Context

Listing search has two ways to match a text query: full-text (exact words, stemmed) and vector (closeness of embeddings). Each misses what the other finds, so the search endpoint also offers a hybrid mode. The two lists have scores on unrelated scales (`ts_rank` against cosine similarity), so they cannot be added; they have to be fused by rank. The vector store is a swap point (ADR 0022) behind the `VectorStore` contract (ADR 0032), and full-text search was planned through Laravel Scout (ADR 0017).

## Decision

- `ListingHybridSearch` runs one SQL statement: a full-text list and a vector list, each the top N active listings that pass the equality filters, fused with Reciprocal Rank Fusion, `score = sum of 1 / (k + rank)` over the lists a listing is in, ordered by score and then id. N is `search.hybrid.candidates` (default 100) and `k` is `search.hybrid.rrf_k` (default 60) in `config/search.php`; both values come from measurements (ADR 0047, `docs/retrieval-eval.md`).
- The vector list reads the pgvector column directly, with table, key and column taken from `PgvectorStore::collection('listings')` (the mapping in `config/vector.php`), and runs through the store's dimension guard, so a vector of the wrong size raises the store's `InvalidArgumentException`. The HNSW settings are applied by `PgvectorStore::withScanSettings`, the one method that sets `hnsw.ef_search` and `hnsw.iterative_scan` transaction-locally; `PgvectorStore::nearest` uses it too (ADR 0044).
- A query without full-text terms is answered from the vector list alone, one whose embedding is a zero vector from the full-text list alone, one that is both gets an empty result. These are fusions over one list, not errors.
- Hybrid mode is PostgreSQL-specific by design. Under any other `VECTOR_STORE` than `pgvector` it throws a `RuntimeException` that names the store and this ADR (HTTP 500); full-text and vector modes are unaffected by the choice of store except that vector mode needs a working store. This follows ADR 0022: an option without an implementation fails loudly and never degrades silently.

## Alternatives considered

- Fusion in the application over the `VectorStore` contract and a Scout search: keeps both swap points intact and lets Elasticsearch or Qdrant take part, but needs two round trips, the candidate lists travel to PHP, filters are applied by two different engines (so candidate depth differs per filter), and the HNSW settings and the tie-break would have to be duplicated. Rejected for the MVP: the swap points have one working implementation each, and the cost of the portability is paid now for no second implementation.
- Elasticsearch BM25 plus kNN with its own rank fusion: one engine for both lists, but a second source of truth next to PostgreSQL (the argument of ADR 0016), 1 to 2 GB of memory (ADR 0017), and a stub today.

## Consequences

Hybrid search is a deliberate hole in ADR 0022: the vector store swap point does not cover it. Switching `VECTOR_STORE` makes hybrid unavailable until another implementation of it exists; the default `mode` of the endpoint is `hybrid`, so with another store clients must ask for `mode=vector` or `mode=fulltext` explicitly. The vector list shares the cost of filtered HNSW scans described in ADR 0044. With `hnsw.iterative_scan = off` an index scan returns at most `hnsw.ef_search` rows, so candidates above it only lengthen the full-text list; this is documented next to the config keys, not guarded in code. `ListingSearch` refuses a limit outside 1 to 50. Under another vector store the default mode answers 500, which the contract and the README state. A later move to Elasticsearch or Qdrant replaces `ListingHybridSearch` behind `ListingSearch`, which the controller and the agent tools call.
