# Vector search

Listings are embedded, the vectors live in PostgreSQL (pgvector 0.8.7) and `GET /api/v1/listings/search` finds the listings closest to a text query. Decisions: ADR 0016, 0032, 0043, 0044. Full-text and hybrid search, and the retrieval metrics of all three modes: [retrieval-eval.md](retrieval-eval.md) (ADR 0045 to 0047).

**The vectors come from the fake embedder** (`App\Shared\Embedding\FakeEmbedder`): deterministic feature hashing of the words of a text into 256 dimensions. Its closeness is lexical (shared words), not semantic. The recall numbers below therefore measure the HNSW index against exact search over those same vectors, not the quality of the search results; that needs a real embedding model and a labelled query set.

## How embeddings are produced, stored and refreshed

- **Text.** `App\Modules\Listings\Embedding\ListingEmbeddingText::text()` is the only place that decides what represents a listing: four lines, in this order: the title; `make model year`; `body type transmission fuel type` (underscores read as spaces); the description. Price, mileage and status are not part of it.
- **Hash.** `ListingEmbeddingText::hash($model, $text)` is SHA-256 over the embedder's `model()` string, a newline and the text. It is stored in `listings.embedding_hash` next to `embedding_model` and `embedded_at`; a text edit and a model change both make it differ from the current one.
- **Columns.** `listings.embedding vector(256)` (nullable), `embedding_model`, `embedding_hash` (`char(64)`), `embedded_at`; an HNSW index `listings_embedding_hnsw` on `embedding` with `vector_cosine_ops`. The dimension comes from `config/embedding.php` when the migration runs and is part of the column type: changing it takes a new migration (alter the column, rebuild the index) followed by `listings:embed --all`.
- **Job.** `App\Modules\Listings\Jobs\EmbedListings` takes a batch of listing ids. It works in three steps so that no lock or connection is held while a (possibly remote) embedder runs: (1) read the rows without a lock and hash their texts, dropping the listings whose stored hash equals the current one; (2) embed the rest in a single `Embedder::embed()` call, outside any transaction (a different number of vectors than texts throws); (3) in one short transaction lock the rows with `FOR UPDATE SKIP LOCKED` and write each vector through `VectorStore::upsert('listings', ...)` plus model, hash and time, only if the row's text still hashes to what was embedded. An all-zero vector (a text without word tokens) is skipped and logged, because the store rejects it. Rows another worker holds locked, ids that no longer exist and rows edited while the embedder ran are counted as `skipped` and picked up by the next run; a locked row has already been embedded by then, so that call is wasted. Every run logs `embedded`, `unchanged`, `empty` and `skipped` at info level. The job has `$tries = 3`, `$timeout = 120` and a backoff of 10 and 60 seconds. A second run over unchanged listings makes no embedder call and no write.
- **Command.** `make embed ARGS="--sync"` (`php artisan listings:embed`) walks listings in id order and dispatches one job per batch (`--batch`, default 200). Without `--sync` the jobs go to the queue and need a worker (`make artisan CMD="queue:work --stop-when-empty"`); counts are then in the log, one line per batch. With `--sync` the command prints `Embedded N, unchanged N, empty N, skipped N.` and, when `skipped` is not zero, a hint to run it again. `--all` ignores the hash and re-embeds everything.
- **No observer.** Nothing edits listings over HTTP in the MVP, so embedding is a backfill (ADR 0043). After a manual edit, `make embed ARGS="--sync"` embeds exactly the changed listings.

Measured locally (20000 listings, fake embedder, one process, `--sync`): the first run printed `Embedded 20000, unchanged 0, empty 0. 100 batches in 32.0 s.` (before the `skipped` count existed), the second `Embedded 0, unchanged 20000, empty 0. 100 batches in 0.8 s.`, and after editing one description `Embedded 1, unchanged 19999, empty 0.`.

## The search path

`ListingSearchController` validates the request (`ListingSearchRequest`) and calls `ListingSearch::search($mode, $query, $limit, $filters)`, which dispatches on `mode` (`fulltext`, `vector`, `hybrid`; default `hybrid`). With `lang=fr` or `lang=es` the search runs over the translation rows instead (docs/multilingual.md, collection `listing_translations`). This section describes `mode=vector`, `App\Modules\Listings\Search\ListingVectorSearch::search($query, $limit, $filters)`; the other modes are in [retrieval-eval.md](retrieval-eval.md) and `docs/architecture.md`. The route is rate limited per client address by the `throttle:listing-search` middleware (`vector.search.rate_limit_per_minute`, `SEARCH_RATE_LIMIT_PER_MINUTE`, default 60 a minute; 429 with `Retry-After`), because each call runs the embedder and an index scan:

1. `Embedder::embed([$query])`. A query without word tokens gives a zero vector and an empty result, not an error.
2. `VectorStore::nearest('listings', $vector, $limit, $filter)` with the equality filters `make`, `model`, `body_type`, `transmission`, `fuel_type`, `dealer_id` and always `status = active`.
3. One query loads the listings with their dealers; the result keeps the store's order and carries `score`, the cosine similarity clamped to 0..1.

`PgvectorStore::nearest` runs in a transaction of its own and sets `hnsw.ef_search` and `hnsw.iterative_scan` with `set_config(..., true)` before the query (transaction-local: nothing reaches the session or connection level, so a pooled connection or an Octane worker does not carry them to the next user). When the caller is already inside a transaction, the store's own transaction is a savepoint and the settings are scoped to the enclosing transaction: they last until that one ends (`tests/Feature/Shared/PgvectorFilteredSearchTest.php` pins this). `ef_search` must be 1 to 1000. Rows with equal scores are ordered by key, so identical requests answer identically. The values are `vector.pgvector.ef_search` and `vector.pgvector.iterative_scan` in `config/vector.php` (`VECTOR_EF_SEARCH`, default 40; `VECTOR_ITERATIVE_SCAN`, default `relaxed_order`; pgvector accepts `off`, `relaxed_order`, `strict_order`).

Why iterative scan: an HNSW scan collects `ef_search` candidates and the `WHERE` filters them afterwards, so a selective filter can leave fewer than `limit` rows (or none). With iterative scan the index keeps producing candidates until `limit` rows pass or the scan has visited `hnsw.max_scan_tuples` tuples (20000 on the installed 0.8.7, from `SHOW hnsw.max_scan_tuples`); on a table much larger than that a very selective filter can still return fewer than `limit` rows. `tests/Feature/Shared/PgvectorFilteredSearchTest.php` proves it on a table where the filter matches 1.3 % of the rows.

```sh
curl 'http://127.0.0.1:8080/api/v1/listings/search?mode=vector&q=family+hybrid+all-wheel+drive&make=Toyota&body_type=suv&limit=5'
```

`PgvectorStore::withScanSettings` is the one place that sets the two HNSW settings; `nearest` and the hybrid search (ADR 0045) both run their vector query through it.

## Benchmark

`make artisan CMD="listings:vector-benchmark --queries=100"` (local and testing only; `--force` elsewhere) prints the tables below as Markdown. It drops and rebuilds `listings_embedding_hnsw` for every build and puts the default index back at the end, even when it fails.

Method:

- 20000 embedded listings (`make seed`, seed 1, then `make embed ARGS="--sync"`), top 10, `fake-hash-v1`, 256 dimensions.
- 100 queries, drawn deterministically: the title plus the first ten words of the description of every 200th listing in id order, embedded like any query. Queries are therefore close to some listing, and the same set is used for every row. Because the queries are sampled from stored texts, they sit closer to the data than real user queries would, which biases recall upward.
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
- Without iterative scan the 1 % filter returned 0.14 rows out of 10 on average: the query is fast because it finds almost nothing. Both iterative modes return 10 rows here. `strict_order` loses recall (0.905 against 0.994); why is a hypothesis, not measured: that strict mode drops candidates that would break the order. `relaxed_order` is the default and the store sorts the rows itself.
- At this table size and selectivity the exact scan is faster (4.7 ms) than the iterative scan (about 10 ms), A measurement with `EXPLAIN (ANALYZE)` on six query vectors (stored embeddings of listings 1, 3001, ... 15001) for the same filter shows the scan removing 517 to 1779 index tuples under `relaxed_order` and 534 to 2115 under `strict_order` before it had 10 matching rows, that is roughly 3 to 11 % of the 20000 rows, not most of the graph; why that costs about twice the sequential scan was not investigated. Iterative scan restores the row count up to `hnsw.max_scan_tuples`; it does not make selective filters cheap. Indexes on the filter columns (a later stage) and the planner's choice between the two plans are the next lever.
- The filtered conclusions rest on one filter (`Lexus` + `sedan`, about 1 % of 20000 rows). How the picture changes with the selectivity (0.1 %, 5 %, 20 %) and with the table size is not measured and is open work; the exact scan beating the index at this point is a result for this point only.
- Everything here is measured on synthetic data with a lexical embedder. Repeat the benchmark when a semantic embedding provider replaces the fake one.

## Re-running

```sh
make artisan CMD="migrate"
make seed                                          # 20000 listings, seed 1
make embed ARGS="--sync"                           # about 30 s
make artisan CMD="listings:vector-benchmark --queries=100"
```
