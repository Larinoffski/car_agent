# 0039. Lists use cursor pagination with the id as the last sort key

## Status

Accepted

## Date

2026-11-27

## Context

Listings are sorted by creation time or price, and many rows share a value (seeded or imported rows with the same timestamp, equal prices). Offset pagination skips or repeats rows when data changes between requests and gets slower with depth.

## Decision

- Lists use Laravel's `cursorPaginate`: `cursor` and `per_page` (default 20, maximum 100) in, `links.next`, `links.prev`, `meta.next_cursor`, `meta.prev_cursor` out. A cursor is opaque; an undecodable one is a 422.
- Every sort ends with `id` in the same direction, so the position of each row is unique and ties cannot produce duplicates or gaps.
- The two orderings that exist get composite indexes `(created_at, id)` and `(price_cents, id)` on `listings`; Postgres scans them backwards for the descending sorts.

## Alternatives considered

- Offset and limit: simple and allows jumping to a page, but unstable under writes and slow at depth.
- A cursor on a single column: breaks on ties.

## Consequences

No total count and no page numbers; clients walk forward or back. A new sort order needs its own tie-broken index.
