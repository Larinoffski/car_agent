# 0043. Embeddings live on the listing row with model and content hash, refreshed by a backfill command

## Status

Accepted

## Date

2026-11-27

## Context

Vector search needs a stored embedding per listing, and the stored vector must be replaced when the listing text changes or when the embedding model changes (ADR 0032 makes `Embedder::model()` the version string for that). Nothing creates or edits listings over HTTP in the MVP: the only writer is `listings:seed`.

## Decision

- The vector is a nullable column `listings.embedding vector(256)`, next to `embedding_model`, `embedding_hash` (`char(64)`) and `embedded_at`. `config/vector.php` maps the collection `listings` to it (ADR 0016, 0032).
- `embedding_hash` is SHA-256 over the embedder's `model()` string and the text built by `ListingEmbeddingText`, so a text edit and a model change both make the stored vector stale.
- The job `EmbedListings` embeds a batch of ids: it skips every listing whose stored hash equals the current one (no embedder call, no write), embeds the rest in one `Embedder::embed()` call outside any transaction, then in one short transaction locks the rows with `FOR UPDATE SKIP LOCKED` and writes vector, model, hash and time only for rows whose text still hashes to what was embedded. A text with an all-zero vector is skipped and reported. Rows locked by another worker, deleted or edited meanwhile are counted as `skipped` and picked up by the next run, so a slow remote embedder holds no lock and no connection, and a failure leaves nothing half-written.
- `php artisan listings:embed` (`make embed`) walks listings in id order and dispatches one job per batch; `--sync` runs them inline and prints the counts, `--all` ignores the hash.
- There is no model observer and no event: refreshing is a backfill run by command. When listings become editable, the writer dispatches `EmbedListings` for the changed ids; nothing else changes.
- The dimension is fixed in the column type. Changing `EMBEDDING_DIMENSIONS` needs a new migration that alters the column and rebuilds the index, then `listings:embed --all`.

## Alternatives considered

- A separate `listing_embeddings` table: lets the embedding be rebuilt without touching `listings`, but adds a join to every search and a second row to keep in step; the project has one embedding model per listing.
- A model observer that embeds on save: nothing saves listings in the MVP, and an observer would call the embedder inside a request or a seeding run.
- Comparing `updated_at` with `embedded_at` instead of a hash: does not notice a model change, and counts an edit of a field that is not part of the text as stale.

## Consequences

A second `listings:embed` run costs one read per batch and no embedder call. A new embedding model invalidates every vector at once, which is the intended behaviour. A queued run needs a worker and logs its counts per batch; only `--sync` prints them. Between a listing edit and the next backfill the stored vector describes the old text.
