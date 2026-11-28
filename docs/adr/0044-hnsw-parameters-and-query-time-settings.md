# 0044. HNSW parameters and query-time settings are chosen from measurements

## Status

Accepted

## Date

2026-11-27

## Context

The HNSW index on `listings.embedding` has build parameters (`m`, `ef_construction`) and query-time settings (`hnsw.ef_search`, `hnsw.iterative_scan`). A filtered approximate search can return fewer rows than asked for, because the index scan collects candidates first and the `WHERE` removes rows afterwards. `docs/vector-search.md` holds the measurements on 20000 listings (the fake hashing embedder: they compare the index with exact search on the same vectors, not semantic quality).

## Decision

- Build parameters stay at pgvector's defaults, `m = 16`, `ef_construction = 64`, set in `config/vector.php` and read by the migration. `m = 32, ef_construction = 128` reached about 0.99 recall at `ef_search = 10` but took three times as long to build and made the index 20 % larger; at `ef_search = 40` the default build already reached 0.998. `m = 8, ef_construction = 32` built faster but lost recall (0.77 to 0.98 at `ef_search` 10 and 40).
- `hnsw.ef_search = 40` (pgvector's default, now explicit in `config/vector.php`): 0.998 recall@10 at 0.46 ms median, against 0.931 at `ef_search = 10` and 1.000 at 100 for 0.64 ms. Exact search took 9.3 ms.
- `hnsw.iterative_scan = relaxed_order`. Without it a selective filter (1 % of the rows) returned 0.14 rows of 10 on average. Both iterative modes returned 10 rows; `relaxed_order` kept recall at 0.994, `strict_order` fell to 0.905. `PgvectorStore` sorts the rows by score itself, so the contract's closest-first holds.
- `PgvectorStore::nearest` sets both through `set_config(..., true)` in a transaction of its own: transaction-local, so nothing reaches the session or connection level and a pooled connection or an Octane worker never carries the settings to the next user. If the caller is already in a transaction, that inner transaction is a savepoint and the settings last until the enclosing transaction ends. `ef_search` is validated to pgvector's 1..1000. The values come from `config/vector.php` (`VECTOR_EF_SEARCH`, `VECTOR_ITERATIVE_SCAN`); the `VectorStore` contract stays free of them (ADR 0032).

## Alternatives considered

- Session-level `SET`: leaks into the next request on a long-lived connection.
- A higher `ef_search` instead of iterative scan: it only raises the candidate list for every query and cannot guarantee `limit` rows under a selective filter.
- Exact search under filters: recall 1.0 and 4.7 ms at this filter and size (faster than the iterative scan, 10 ms), but it grows with the table while the index scan does not; a B-tree index on the filter columns is a later stage.

## Consequences

Every nearest-neighbour query costs one extra statement for the settings. Changing `m` or `ef_construction` means rebuilding the index (`listings:vector-benchmark` shows how long that takes). A filter that matches very few rows makes the iterative scan walk further into the index, up to `hnsw.max_scan_tuples` (20000 on the installed 0.8.7, not changed): on a larger table a very selective filter can still return fewer than `limit` rows. The filtered numbers come from one filter at about 1 % selectivity on 20000 rows; a sweep over selectivity and table size is open work. The measurements come from synthetic data and a lexical embedder; they must be repeated when a semantic embedding provider replaces the fake one.
