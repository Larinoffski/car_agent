# 0040. Money is stored and exchanged as integer cents

## Status

Accepted

## Date

2026-11-27

## Context

Prices are compared, filtered and sorted. Floating-point money rounds, and the database and JSON would then disagree on equality.

## Decision

`listings.price_cents` is a `bigint` with a non-negative check; the model casts it to `int`; the API takes `price_min` and `price_max` and returns `price_cents`, all in Canadian cents. No float or decimal appears on the way.

## Alternatives considered

- `numeric(12,2)` dollars: exact, but PHP and JSON clients get strings or floats.
- Floats: rejected, they cannot represent most prices exactly.

## Consequences

Clients format the value for display. Currency is implicitly CAD; a second currency would need a column.
