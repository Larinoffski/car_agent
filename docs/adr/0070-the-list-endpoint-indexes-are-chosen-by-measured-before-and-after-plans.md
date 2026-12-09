# 0070. The indexes of the list endpoint are chosen by measured before and after plans

## Status

Accepted

## Date

2026-11-29

## Context

`GET /api/v1/listings` filters on eleven columns and sorts three ways with cursor pagination (ADR 0039). `listings` had indexes only for the two cursor orders and `dealer_id`; ADR 0039 chose those two without a measurement. The filter columns were left unindexed "until measured". On the 20000 local listings every query is fast, so the choice needed a table big enough to show plans.

## Decision

- The indexes are chosen from `EXPLAIN (ANALYZE, BUFFERS)` of the endpoint's own queries on 200000 synthetic listings in a separate database, before and after each candidate. The numbers are in [docs/db-performance.md](../db-performance.md); `make explain` (`db:explain-listings`) repeats them, taking the SQL from `ListingController` itself.
- An index is kept only if it pays for a query of the set, and its size and write cost are recorded. Kept: `listings_active_created_idx` `(created_at, id)` and `listings_active_price_idx` `(price_cents, id)`, both `WHERE status = 'active'`, replacing the two non-partial indexes of the same columns (10 percent fewer rows and buffers read on seven queries, 5.6 MB each against 8.4 and 8.7 MB, of which 0.6 MB is the partial condition and the rest is that a fresh build is denser, the same write cost); `listings_make_model_year_idx` `(make, model, year)` (a model in one year: 28.5 ms and a sequential scan to 0.13 ms; the make prefix serves a filter that matches nothing); `listings_active_dealer_created_idx` `(dealer_id, created_at, id) WHERE status = 'active'` (a dealer's newest listings: 3406 rows read to 21, 1.3 ms to 0.013 ms); `listings_active_spec_idx` `(body_type, fuel_type, transmission) WHERE status = 'active'` (a filter on make and transmission that matches nothing: 224 ms to 1.1 ms; it changes no other query).
- Keeping `listings_active_spec_idx` is a judgement call, not a measured win on real data: it serves one query, which returns an empty result on synthetic data. Extended statistics fixed the same query without write cost and were rejected because they cover one pair of columns, not because they were worse. Whoever finds that real queries never look like it can drop this index and the other four stay valid.
- `listings_dealer_id_index` stays, for the foreign key, which must find sold listings too.
- Not added: a dealer index for the price order (1.3 ms against 7 MB and a write cost), single-column indexes on the three low-selectivity filters (the walk of the sort index already answers them in under 0.5 ms), extended statistics (one correlated pair, not a general fix), an index on `mileage_km`.
- The migration builds and drops with `CONCURRENTLY` outside a transaction, builds before it drops, and drops an invalid index that a failed build left, so it can be run again after a failure half-way.
- The deep cursor page is not fixed by any index and was fixed by the query. `cursorPaginate` writes the position as an `OR` that PostgreSQL cannot use as an index bound, so with the indexes alone the cost grew with the depth (100022 rows read for the page after 100000 listings, 135 ms). `ListingController::index` now adds, when the request carries a cursor that `ListingIndexRequest` has accepted, a redundant row comparison next to Laravel's predicate: `(created_at, id) < (?, ?)` for `newest`, `(price_cents, id) > (?, ?)` for `price_asc`, `(price_cents, id) < (?, ?)` for `price_desc`, the mirrored operator for a cursor that points back; the direction is read from the cursor's own flag. `cursorPaginate`, the opaque cursor and the response are unchanged and the pages are identical (`tests/Feature/Api/ListingRowValueCursorTest.php`). Measured through the controller on 200000 listings: 100022 rows, 100524 buffers, 133.3 ms before; 21 rows, 25 buffers, 0.017 ms after. No index changed for this.

## Alternatives considered

- Indexes on every filter column: the most write cost for queries that are already answered in a fraction of a millisecond; the measurements show only three that matter.
- Keeping the non-partial cursor indexes next to the partial ones: nothing reads them, they cost a write each.
- Choosing by the plan alone, without timing and buffers: the plan of the empty-result and the one-year queries looks reasonable until the rows read are counted.
- Extended statistics instead of the body-type index: no write cost, but it covers one pair of columns and is only as good as the last `ANALYZE`.

## Consequences

- Writes to `listings` maintain five more indexes than a table with the primary key and `dealer_id`: about one to two microseconds per row each on the scratch table, measured without the HNSW and GIN indexes, so the real relative cost on `listings` is unmeasured.
- Marking a listing sold updates `status`, a column used in the predicates of the partial indexes, so it is not a HOT update; its cost was not measured.
- The migration is a single deploy step: an invalid index is also the in-progress state of a concurrent build, so two `migrate` runs at once would drop each other's build, and `CREATE/DROP INDEX CONCURRENTLY` waits for older transactions with no timeout here.
- Every cursor request carries a second, redundant condition; a new sort order must add its row comparison in `ListingController::boundByCursorRow` or its deep pages cost the walk again.
- A query that orders by `created_at` or `price_cents` without `status = 'active'` can no longer use an index. Nothing issues one; a new one must add the filter or add an index.
- The numbers come from uniform synthetic data on one machine. Real skew can move a query across the line (docs/db-performance.md says in which directions); `make explain` on real data is the check.
