# 0046. Ranked full-text search for listings uses a tsvector column directly, not Laravel Scout

## Status

Accepted

## Date

2026-11-27

## Context

ADR 0017 chose full-text search through Laravel Scout and Elasticsearch, with Scout's `database` engine as the default driver (ADR 0022). Hybrid search (ADR 0045) needs a ranked full-text list that is filtered and fused inside one SQL statement. Scout's database engine searches with `LIKE` or a plain full-text clause and returns models; it does not return a rank that can be fused, and no model uses `Searchable` yet.

## Decision

- `listings.search_vector` is a `tsvector` generated column (stored) over the title (weight A), make and model (B) and description (C), with a GIN index `listings_search_vector_gin`. A generated column keeps itself current on every insert and update of its source columns, so no observer, trigger or backfill command is needed, unlike the embedding (ADR 0043), which depends on a remote call.
- The text search configuration is `english`, written into the migration (a migration must mean the same whenever it runs); queries read `search.fulltext.config` in `config/search.php`, and a test fails if it differs from the configuration in the column's generation expression. The French configuration of a later stage needs a migration that recreates the column and the index. The table rewrite and the plain `CREATE INDEX` suit this stack; a populated production table would need `CREATE INDEX CONCURRENTLY` outside a transaction.
- `ListingFullTextSearch` ranks with `ts_rank` and breaks ties by id. The query parser is `search.fulltext.parser`: `websearch` (the default, ADR 0047) or `or`; `or` exists only as an alternative for the retrieval evaluation, and `plain` was dropped because it measured identical to `websearch`.
- Scout is not used for listings. ADR 0017 stays in force for what it says about Elasticsearch as the full-text engine behind Scout; this ADR narrows it: ranked full-text search over listings is PostgreSQL, behind `ListingSearch`. The `SCOUT_DRIVER` swap point governs no listing search at present.

## Alternatives considered

- Scout's database engine: no usable rank, no way to fuse it in SQL. Rejected.
- Scout with Elasticsearch: needs the service and a stub is all that exists; it makes hybrid fusion application-side (ADR 0045).
- A maintained column (trigger or application code): more code to keep correct than `GENERATED ALWAYS AS ... STORED`; the only advantage, recomputation under a different configuration per row, is a later multilingual concern.

## Consequences

Adding the column rewrote the table once: on 20000 listings the migration took about 2 s and the GIN index is 2 MB. Every write of a listing recomputes the vector. `search_vector` and `embedding` are excluded from the listing read paths (`Listing::withoutEmbedding()`). The tsvector has no body type, transmission or fuel columns: an attribute that is not in the title, make, model or description is not searchable as text. Elasticsearch stays an option behind `ListingSearch` and would need its own measurement with the golden set.
