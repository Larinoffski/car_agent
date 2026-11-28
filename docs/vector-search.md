# Vector search

Listings are embedded, the vectors live in PostgreSQL (pgvector 0.8.7) and `GET /api/v1/listings/search` finds the listings closest to a text query. Decisions: ADR 0016, 0032, 0043, 0044.

**The vectors come from the fake embedder** (`App\Shared\Embedding\FakeEmbedder`): deterministic feature hashing of the words of a text into 256 dimensions. Its closeness is lexical (shared words), not semantic. The recall numbers below therefore measure the HNSW index against exact search over those same vectors, not the quality of the search results; that needs a real embedding model and a labelled query set.

## How embeddings are produced, stored and refreshed

- **Text.** `App\Modules\Listings\Embedding\ListingEmbeddingText::text()` is the only place that decides what represents a listing: four lines, in this order: the title; `make model year`; `body type transmission fuel type` (underscores read as spaces); the description. Price, mileage and status are not part of it.
- **Hash.** `ListingEmbeddingText::hash($model, $text)` is SHA-256 over the embedder's `model()` string, a newline and the text. It is stored in `listings.embedding_hash` next to `embedding_model` and `embedded_at`; a text edit and a model change both make it differ from the current one.
- **Columns.** `listings.embedding vector(256)` (nullable), `embedding_model`, `embedding_hash` (`char(64)`), `embedded_at`; an HNSW index `listings_embedding_hnsw` on `embedding` with `vector_cosine_ops`. The dimension comes from `config/embedding.php` when the migration runs and is part of the column type: changing it takes a new migration (alter the column, rebuild the index) followed by `listings:embed --all`.
- **Job.** `App\Modules\Listings\Jobs\EmbedListings` takes a batch of listing ids. It reads the batch in one transaction (`FOR UPDATE SKIP LOCKED`), drops the listings whose stored hash equals the current one, embeds the rest in a single `Embedder::embed()` call and writes each vector through `VectorStore::upsert('listings', ...)` plus model, hash and time. An all-zero vector (a text without word tokens) is skipped and logged, because the store rejects it. A second run over unchanged listings makes no embedder call and no write.
- **Command.** `make embed ARGS="--sync"` (`php artisan listings:embed`) walks listings in id order and dispatches one job per batch (`--batch`, default 200). Without `--sync` the jobs go to the queue and need a worker (`make artisan CMD="queue:work --stop-when-empty"`); counts are then logged per batch. With `--sync` the command prints `Embedded N, unchanged N, empty N.` `--all` ignores the hash and re-embeds everything.
- **No observer.** Nothing edits listings over HTTP in the MVP, so embedding is a backfill (ADR 0043). After a manual edit, `make embed ARGS="--sync"` embeds exactly the changed listings.

Measured locally (20000 listings, fake embedder, one process, `--sync`): the first run printed `Embedded 20000, unchanged 0, empty 0. 100 batches in 32.0 s.`, the second `Embedded 0, unchanged 20000, empty 0. 100 batches in 0.8 s.`, and after editing one description `Embedded 1, unchanged 19999, empty 0.`.

## The search path

`ListingSearchController` validates the request (`ListingSearchRequest`), `App\Modules\Listings\Search\ListingVectorSearch::search($query, $limit, $filters)` does the work:

1. `Embedder::embed([$query])`. A query without word tokens gives a zero vector and an empty result, not an error.
2. `VectorStore::nearest('listings', $vector, $limit, $filter)` with the equality filters `make`, `model`, `body_type`, `transmission`, `fuel_type`, `dealer_id` and always `status = active`.
3. One query loads the listings with their dealers; the result keeps the store's order and carries `score`, the cosine similarity clamped to 0..1.

`PgvectorStore::nearest` runs in a transaction of its own and sets `hnsw.ef_search` and `hnsw.iterative_scan` with `set_config(..., true)` before the query (transaction-local: nothing leaks into a pooled connection or an Octane worker). The values are `vector.pgvector.ef_search` and `vector.pgvector.iterative_scan` in `config/vector.php` (`VECTOR_EF_SEARCH`, default 40; `VECTOR_ITERATIVE_SCAN`, default `relaxed_order`; pgvector accepts `off`, `relaxed_order`, `strict_order`).

Why iterative scan: an HNSW scan collects `ef_search` candidates and the `WHERE` filters them afterwards, so a selective filter can leave fewer than `limit` rows (or none). With iterative scan the index keeps producing candidates until `limit` rows pass. `tests/Feature/Shared/PgvectorFilteredSearchTest.php` proves it on a table where the filter matches 1.3 % of the rows.

```sh
curl 'http://127.0.0.1:8080/api/v1/listings/search?q=family+hybrid+all-wheel+drive&make=Toyota&body_type=suv&limit=5'
```

## Benchmark

`make artisan CMD="listings:vector-benchmark --queries=100"` (local and testing only; `--force` elsewhere) prints the tables below as Markdown. It drops and rebuilds `listings_embedding_hnsw` for every build and puts the default index back at the end, even when it fails.

Method:

- 20000 embedded listings (`make seed`, seed 1, then `make embed ARGS="--sync"`), top 10, `fake-hash-v1`, 256 dimensions.
- 100 queries, drawn deterministically: the title plus the first ten words of the description of every 200th listing in id order, embedded like any query. Queries are therefore close to some listing, and the same set is used for every row.
- Exact search is the same query with `enable_indexscan = off` (the command checks the plan has no HNSW index scan): a sequential scan and sort.
- recall@10 is tie-aware: many listings share a text pattern and so an identical similarity, so a found listing counts when it is at least as close as the exact 10th one. Counting by id would punish the index for ties.
- Latency is the wall time of `PgvectorStore::nearest` seen from PHP in the `app` container (so it includes the `set_config` statement, the literal and the round trip to Postgres), median and nearest-rank p95 over the 100 queries after one untimed warm-up pass.
- Machine: Docker Desktop on macOS (aarch64), PostgreSQL 18.7, `shared_buffers` 128MB, `maintenance_work_mem` 64MB, one client. Absolute milliseconds depend on the machine; the ratios are what matter.
- HNSW builds are not deterministic (parallel build), so recall of the same parameters differs a little between runs: over three runs, the default build at `ef_search = 40` gave 0.988 to 0.998, `m = 8` at `ef_search = 10` gave 0.768 to 0.887. Latency varies by a few tenths of a millisecond. The tables are one run (2026-11-27).

### Recall and latency by index build and `ef_search`

| index build | ef_search | recall@10 | median ms | p95 ms |
|---|---|---|---|---|
| m=8, ef_construction=32 | 10 | 0.768 | 0.31 | 0.38 |
| m=8, ef_construction=32 | 40 | 0.979 | 0.41 | 0.55 |
| m=8, ef_construction=32 | 100 | 0.995 | 0.53 | 0.66 |
| m=8, ef_construction=32 | 200 | 0.998 | 0.72 | 0.92 |
| m=32, ef_construction=128 | 10 | 0.986 | 0.43 | 0.56 |
| m=32, ef_construction=128 | 40 | 0.998 | 0.62 | 0.82 |
| m=32, ef_construction=128 | 100 | 1.000 | 0.96 | 1.58 |
| m=32, ef_construction=128 | 200 | 1.000 | 1.53 | 2.15 |
| m=16, ef_construction=64 (default) | 10 | 0.931 | 0.33 | 0.45 |
| m=16, ef_construction=64 (default) | 40 | 0.998 | 0.46 | 0.62 |
| m=16, ef_construction=64 (default) | 100 | 1.000 | 0.64 | 0.82 |
| m=16, ef_construction=64 (default) | 200 | 1.000 | 0.93 | 1.18 |

Exact search (sequential scan, no index): median 9.34 ms, p95 11.99 ms.

### Index build

| index build | build time s | index size |
|---|---|---|
| m=8, ef_construction=32 | 0.7 | 26 MB |
| m=32, ef_construction=128 | 4.7 | 31 MB |
| m=16, ef_construction=64 (default) | 1.6 | 26 MB |

Index size is `pg_relation_size` of the index; most of it is the 20000 vectors of 1 KB each, so `m` changes it little.

### Filtered search

`make = Lexus`, `body_type = sedan`, `status = active`: 216 of 17929 active listings (the combination closest to 1 % of them), limit 10, `ef_search` 40, default index. The 100 queries are the same as above, so most are far from the filtered rows, which is the hard case.

| iterative_scan | rows returned (mean) | rows returned (min) | recall@10 | median ms | p95 ms |
|---|---|---|---|---|---|
| off | 0.14 | 0 | 0.014 | 0.53 | 0.75 |
| relaxed_order | 10.00 | 10 | 0.994 | 9.95 | 18.01 |
| strict_order | 10.00 | 10 | 0.905 | 9.98 | 17.40 |
| exact (sequential scan) | 10 | 10 | 1.000 | 4.72 | 5.65 |

### Reading the numbers

- The default build is enough: at `ef_search` 40 it has 0.998 recall at 0.46 ms, about twenty times faster than the exact scan. `m = 32` buys little at that setting for three times the build time; `m = 8` is cheaper to build and visibly worse at small `ef_search`.
- `ef_search` trades latency for recall; beyond 40 the gain is in the third decimal.
- Without iterative scan the 1 % filter returned 0.14 rows out of 10 on average: the query is fast because it finds almost nothing. Both iterative modes return 10 rows. `strict_order` loses recall (0.905), presumably because it drops candidates that would break the order (pgvector's documentation describes the modes); `relaxed_order` is the default and the store sorts the rows itself.
- At this table size and selectivity the exact scan is faster (4.7 ms) than the iterative scan (about 10 ms), since the scan has to walk a large part of the graph to meet 216 rows among 20000. Iterative scan guarantees the row count; it does not make selective filters cheap. Indexes on the filter columns (a later stage) and the planner's choice between the two plans are the next lever.
- Everything here is measured on synthetic data with a lexical embedder. Repeat the benchmark when a semantic embedding provider replaces the fake one.

## Re-running

```sh
make artisan CMD="migrate"
make seed                                          # 20000 listings, seed 1
make embed ARGS="--sync"                           # about 30 s
make artisan CMD="listings:vector-benchmark --queries=100"
```
