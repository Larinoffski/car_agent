# Database performance: the indexes of the list endpoint

The indexes of `listings` that serve `GET /api/v1/listings` were chosen from `EXPLAIN (ANALYZE, BUFFERS)` of the endpoint's real queries on 200000 listings, before and after. The decision is ADR 0070. Lock ordering for leads is a different matter: ADR 0071 and the "Locking" section of [events.md](events.md).

## How it was measured

- `make explain` (`php artisan db:explain-listings`, `--runs=` timed runs per query, default 7) prints one row per query: the plan nodes, the rows the table scans read and the rows returned, shared buffers (hit/read) and the median execution time. The first run of each query is a warm-up and is dropped.
- The SQL is not written by hand: each query is a request to the listings API that goes through the HTTP kernel with the connection in pretend mode, so what is explained is what `ListingController` builds for those parameters (`app/Modules/Listings/Benchmark`). The runs are in a read-only transaction. The command refuses to run outside `local` and `testing` without `--force`; it explains a database, so under `--force` it executes the queries there.
- "Rows read" is the sum over the table scans of the rows they returned plus the rows a filter or recheck discarded, over all loops; for a bitmap scan the index entries are not counted. A parallel sequential scan is counted over all its workers.
- The database: a separate `car_agent_bench` in the same PostgreSQL 18.7 container as the local stack (never `car_agent`), seeded with `listings:seed --count=200000 --dealers=200` (20136 of them `sold`, the rest `active`), `ANALYZE`d, default settings (`shared_buffers` 128 MB, `work_mem` 4 MB, `random_page_cost` 4, two parallel workers). The `listings` table is 156 MB, so it does not fit into `shared_buffers`; the rest of it is read from the operating system's cache. The bench database was dropped when the stage ended.
- Every candidate was measured alone and, at the end, together, always with `ANALYZE` first. The write cost is the time of `INSERT ... SELECT` of 100000 listing rows (the columns without `embedding` and `search_vector`) into a scratch table that has the primary key and the candidate index, median of three runs, two passes.

## The query set

| # | Query | Parameters |
|---|---|---|
| 1 | newest, first page | none |
| 2 | deep cursor page | `cursor` of the 100001st active listing in the newest-first order |
| 3 | make + model + year range | `make=Toyota&model=Corolla&year_min=2015&year_max=2022` (1340 active) |
| 4 | make + model + one year | `make=Toyota&model=Corolla&year_min=2012&year_max=2012` (180 active) |
| 5 | body type + fuel type | `body_type=suv&fuel_type=hybrid` (10683 active) |
| 6 | price range, by price | `price_min=2000000&price_max=2500000&sort=price_asc` (19013 active) |
| 7 | mileage_max, newest | `mileage_max=40000` |
| 8 | make + body type + transmission | `make=Ford&body_type=pickup&transmission=automatic` (2864 listings) |
| 9 | empty result: make + transmission | `make=Tesla&transmission=manual` (no such listing: Teslas are automatic) |
| 10 | one dealer | `dealer_id=42` (1033 listings) |
| 11 | one dealer, by price | `dealer_id=42&sort=price_asc` |
| 12 | single listing | `GET /api/v1/listings/{id}` |

Queries 4, 9 and 11 were added after the first run showed that the first set was too easy: on uniform data a filter that matches 1 to 10 percent of the rows is found by walking the sort index, so the interesting queries are the ones that match very few rows or none.

## Before and after

200000 listings, 15 timed runs per query, warm cache. "Buffers" is hit plus read. The plans are in the next table. Query 2 "after" is the state after the row-value bound in `ListingController` (see "The deep cursor page"); with the indexes alone it read 100022 rows, 100405 buffers and took 135.0 ms. The bench database was built again for that measurement (the same seeder and size; the data is random, so the other rows of the set came out within a few buffers of the table, with the same plans).

| Query | Rows read before | Buffers before | ms before | Rows read after | Buffers after | ms after |
|---|---|---|---|---|---|---|
| 1 newest, first page | 26 | 29 | 0.014 | 21 | 24 | 0.012 |
| 2 deep cursor page | 111194 | 111765 | 156.9 | 21 | 25 | 0.017 |
| 3 make + model + year range | 3250 | 3270 | 1.17 | 1505 | 1452 | 0.98 |
| 4 make + model + one year | 200001 | 20054 | 28.5 | 203 | 204 | 0.13 |
| 5 body type + fuel type | 463 | 468 | 0.18 | 412 | 417 | 0.11 |
| 6 price range, by price | 24 | 27 | 0.021 | 21 | 24 | 0.017 |
| 7 mileage_max, newest | 122 | 126 | 0.058 | 104 | 108 | 0.031 |
| 8 make + body type + transmission | 1647 | 1659 | 0.56 | 1485 | 1494 | 0.42 |
| 9 empty result | 200000 | 201036 | 223.7 | 0 | 105 | 1.11 |
| 10 one dealer | 3406 | 3427 | 1.31 | 21 | 24 | 0.013 |
| 11 one dealer, by price | 3624 | 3636 | 1.28 | 3262 | 3265 | 1.00 |
| 12 single listing | 1 | 4 | 0.006 | 1 | 4 | 0.005 |

| Query | Plan before | Plan after |
|---|---|---|
| 1, 2, 5, 7, 8 | Index Scan `listings_created_at_id_index` | Index Scan `listings_active_created_idx` (for 2 with the cursor row as the index condition, not a filter) |
| 6, 11 | Index Scan `listings_price_cents_id_index` | Index Scan `listings_active_price_idx` |
| 3 | Index Scan `listings_created_at_id_index` | Sort, Bitmap Heap Scan, Bitmap Index Scan `listings_make_model_year_idx` |
| 4 | Gather Merge, Sort, parallel Seq Scan | Sort, Bitmap Heap Scan, Bitmap Index Scan `listings_make_model_year_idx` |
| 9 | Index Scan `listings_created_at_id_index` (the whole index, nothing found) | Sort, Bitmap Heap Scan, BitmapAnd of `listings_make_model_year_idx` and `listings_active_spec_idx` |
| 10 | Index Scan `listings_created_at_id_index` | Index Scan `listings_active_dealer_created_idx` |
| 12 | Index Scan `listings_pkey` | the same |

Index sizes (`pg_relation_size`): before, `listings_created_at_id_index` 8392 kB and `listings_price_cents_id_index` 8688 kB; after, the five new indexes below, about 20.5 MB together. The two old ones were built by the seeder's inserts in random order and are about a third larger than a fresh build of the same index (6176 kB and 6184 kB, measured): of the drop from 8.4 to 5.6 MB, 2.2 MB is the rebuild and 0.6 MB the partial condition.

## Decisions

Kept, each because it pays for a query of the set:

| Index | Serves | Evidence | Size | Write cost |
|---|---|---|---|---|
| `listings_active_created_idx` `(created_at, id) WHERE status = 'active'` | the newest-first order: 1, 2, 5, 7, 8 and the cursor of every page | 10 percent fewer rows and buffers read (the sold rows are not in it); the milliseconds moved by less than the noise between runs on the shallow queries. Replaces `listings_created_at_id_index`. | 5560 kB | the same as a non-partial index: 321 and 337 ms per 100000 rows against 302 and 311 for the non-partial one, within the noise of 15 percent |
| `listings_active_price_idx` `(price_cents, id) WHERE status = 'active'` | the price orders: 6, 11 | the same 10 percent. Replaces `listings_price_cents_id_index`. | 5568 kB | 303 and 309 ms against 312 and 383 for the non-partial one |
| `listings_make_model_year_idx` `(make, model, year)` | 3, 4, and the make prefix of 9 | 4: 28.5 ms and a sequential scan to 0.13 ms and 203 rows. 3: half the rows read, the same time (the sort of 1505 rows costs what the walk of 3250 did). | 1440 kB | 337 and 351 ms per 100000 rows (plus about 150 over the bare table) |
| `listings_active_dealer_created_idx` `(dealer_id, created_at, id) WHERE status = 'active'` | 10 | 3406 rows to 21, 1.3 ms to 0.013 ms | 7152 kB | 300 and 324 ms |
| `listings_active_spec_idx` `(body_type, fuel_type, transmission) WHERE status = 'active'` | 9 | 223.7 ms to 1.1 ms: with it the planner combines it with the make index and finds that nothing matches. It changes no other query of the set. | 1288 kB | 347 and 355 ms |

Keeping `listings_active_spec_idx` is a judgement call, not a measured win on real data. It pays for one query of the set, and that query returns an empty result on synthetic data (Teslas are all automatic, so `make=Tesla&transmission=manual` matches nothing); whether real traffic sends such queries is unknown. Extended statistics fixed the same query without any write cost (next section) and were rejected only because they cover one pair of columns. If the index is dropped the other four stay valid, and the cost of keeping it is 1288 kB and one more index to maintain on every write.

`listings_dealer_id_index` stays: the foreign key needs an index on the whole column to delete a dealer's listings (sold ones included), which the partial dealer index cannot do. `listings_pkey`, the HNSW index and the GIN index are not part of this decision.

The two old cursor indexes are dropped in the same migration: nothing but `ListingController` orders listings by `created_at` or `price_cents`, and it always filters on `status = 'active'`, so no query needs the sold rows in them. After the drop every query of the set was measured again (the table above): none read more rows or buffers than before. Whether the planner uses a partial index when the status is a bound parameter was checked with `PREPARE` and seven executions, past the five that PostgreSQL plans with the values: the partial index was used each time.

Write cost, for sets of indexes on the scratch table, 100000 rows, median of three, two passes: 509 and 515 ms for the old three (`created`, `price`, `dealer_id`), 800 and 840 ms for the new `created`, `price`, `make_model_year` and `dealer_created` plus `dealer_id` (the body-type composite was measured alone, 347 and 355 ms, and adds about as much again), against 187 and 197 ms for the primary key alone. That is roughly one to two microseconds per row for each index. The scratch table has no HNSW or GIN index, which cost much more per row on the real table, so the real relative cost of the new indexes on `listings` is unmeasured: it is probably smaller than the 60 percent seen here (old three to the new four plus `dealer_id`), but that is an expectation, not a figure.

Marking a listing sold (`listings:mark-sold`) updates `status`, a column that appears in the predicates of four of the partial indexes (and in the spec index). PostgreSQL does not make an update HOT when it changes a column used in an index predicate, so the new row version gets an entry in every index of the table (the HNSW and GIN indexes included). Its cost was not measured; marking sold is rare next to inserts and reads.

## What did not get an index, and why

| Candidate | Result | Decision |
|---|---|---|
| `(dealer_id, price_cents, id) WHERE status = 'active'` | query 11 went from 3624 rows to 21 and from 1.3 to 0.015 ms | not added: it serves only a dealer's listings by price, the baseline is 1 ms, and it is another 7152 kB and another index to write. Add it if dealer pages sorted by price become common. |
| A non-partial `(created_at, id)` and `(price_cents, id)` next to the partial ones | nothing uses them | dropped |
| Single-column indexes on `body_type`, `fuel_type`, `transmission`, or a composite without the make prefix | not built: a filter on one of them keeps 10 to 50 percent of the rows, and the walk of the sort index finds 21 matches in a few hundred rows (queries 5, 7, 8: 0.03 to 0.4 ms). The composite of the three that was kept helps only when almost nothing matches (query 9), and then only together with the make index. | the low-selectivity filters need nothing for the common case; the kept composite is insurance against the empty and the rare result. |
| Extended statistics `CREATE STATISTICS ... (dependencies, mcv) ON make, transmission` | with the make index, query 9 went from 250 ms to 3.4 ms, without any write cost; a statistics object over all five of `make, model, body_type, fuel_type, transmission` did not change it | not added: it fixes one pair of correlated columns that was found by looking for the failure, the composite index covers more combinations, and a statistics object is filled by `ANALYZE`, not by the migration. Worth revisiting if a real catalogue has more correlated pairs. |
| An index on `mileage_km` | not built: query 7 reads 104 rows | no |
| `(created_at, id)` as a covering index | not built; the endpoint reads the whole row, so a heap fetch is needed anyway | no |

## The deep cursor page: fixed by the query, not by an index

With the indexes alone, query 2 read 100022 rows to return 21, 135 ms, and no index changes that. Laravel's `cursorPaginate` writes the position as `(created_at < ? OR (created_at = ? AND id < ?))`, which PostgreSQL cannot use as a bound on a btree: it walks the index from the newest listing and discards every row before the cursor, and the cost grows with the depth. The same position written as a row comparison, `(created_at, id) < (?, ?)`, uses the index as the starting point. Measured by hand on the same database and the same cursor with the endpoint's column list:

| Form | Plan | Rows removed by filter | Buffers | Execution time |
|---|---|---|---|---|
| `created_at < ? OR (created_at = ? AND id < ?)` | Index Scan Backward, filter | 100001 | 100405 (hit plus read) | 137 ms warm |
| `(created_at, id) < (?, ?)` | Index Scan Backward, Index Cond | 0 | 24 | 0.017 ms warm |

What fixed it is a change of the query, and no index: `ListingController::index` keeps `cursorPaginate`, the opaque cursor, the response and the validation of `ListingIndexRequest`, and when the request carries a cursor (which has passed that validation) it adds the row comparison next to Laravel's predicate: `(created_at, id) < (?, ?)` for `newest`, `(price_cents, id) > (?, ?)` for `price_asc`, `(price_cents, id) < (?, ?)` for `price_desc`. The direction is read from the cursor itself: a cursor that points to the next items takes the operator of the sort, a cursor that points back (`prev`) takes the mirror of it. Laravel's predicate stays as a cheap filter and the two are equivalent, so the page and its cursors are identical; `tests/Feature/Api/ListingRowValueCursorTest.php` pages through rows that tie on `created_at` and on `price_cents` forwards and backwards for the three sorts and compares every page and cursor with `cursorPaginate` alone.

Measured through the controller on the 200000-row bench database (`make explain`, which captures the SQL of the endpoint, so it includes the bound), the deep page of the newest-first order:

| | Plan | Rows read | Buffers (hit plus read) | Median of 15 runs |
|---|---|---|---|---|
| without the bound | Index Scan `listings_active_created_idx`, filter | 100022 | 100524 | 133.3 ms |
| with the bound | Index Scan `listings_active_created_idx`, row comparison as index condition | 21 | 25 | 0.017 ms |

The price sorts use the same form on `listings_active_price_idx`; only the newest-first deep page is in the query set.

## The migration

`2026_11_29_150000_replace_listing_list_indexes.php` builds the five indexes with `CREATE INDEX CONCURRENTLY` first and then drops the two old ones with `DROP INDEX CONCURRENTLY`, outside a transaction (`$withinTransaction = false`), so writes continue during the build. A build that fails (a crash, a cancelled run, a deadlock with another session) leaves an invalid index of that name; the next run finds it in `pg_index`, drops it and builds it again, and leaves a valid one alone, so the migration can be run again after any failure half-way (tested with a real invalid index). An invalid index is also the in-progress state of a concurrent build, so two `migrate` runs at the same time would drop each other's build: run it as a single deploy step. `CREATE INDEX CONCURRENTLY` and `DROP INDEX CONCURRENTLY` wait for transactions that are older than the statement, and there is no timeout here, so a long transaction on `listings` delays the migration for as long as it lasts. `down()` builds the two old indexes back and drops the five. On the 200000-row bench database up took 0.6 to 0.8 s; on the 20000-row local database 0.1 s. The migration was also applied to the local `car_agent` database with `migrate --path`: the counts (20000 listings, 40000 translations, 54 documents, 20000 embeddings) and `pg_index.indisvalid` were checked afterwards.

## Reading the numbers honestly

- One machine, one PostgreSQL container on Docker Desktop, default settings, `random_page_cost` 4 (the default for spinning disks; on SSD storage the planner would prefer index scans more often), a table that does not fit into `shared_buffers` but sits in the operating system's cache. The "warm cache" times are warm in that sense. A cold cache or another machine changes the milliseconds, not the rows and buffers read, which are the numbers to trust more.
- The data is synthetic and close to uniform: every dealer has about 1000 listings, every model about 2800, the status is 10 percent sold by a coin flip, and `created_at` is independent of everything. That is the case in which walking the sort index is cheap. Real data is skewed: a few makes and dealers hold most listings and most dealers have few, listings of one dealer are published together, sold listings accumulate until they outnumber the active ones, and price and year correlate. Skew moves the results in both directions: a filter on a popular make is as cheap as here, a filter on a rare one is the query-4 and query-9 case, a dealer with fewer than 21 active listings forces the walk of the whole sort index (the dealer index is what prevents that), and a large share of sold listings makes the partial indexes more valuable than the 10 percent measured here.
- Differences below about 15 percent in time are noise: the same plan measured 1.17, 1.22 and 1.25 ms in three runs. The rows and buffers do not vary between runs.
- The queries explained are the ones of the list endpoint with the filters in the set. The three search modes (`/api/v1/listings/search`) filter with the same columns but rank by a vector or full-text score and were not part of this stage.
- The write cost was measured on a scratch table without the HNSW and GIN indexes, with a single connection and no concurrent readers.
