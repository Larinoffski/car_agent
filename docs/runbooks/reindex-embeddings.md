# Runbook: re-embed after the embedding model or its dimension changes

Vectors are stored on the row next to the model and the hash they were made from (ADR 0043), so the backfill commands know what is stale by themselves. Where the vectors are used: [../vector-search.md](../vector-search.md), [../multilingual.md](../multilingual.md), [../rag.md](../rag.md). Nothing here was run against a real embedder: the only one is the hashing `fake` (`fake-hash-v1`, 256 dimensions) and `openai` is a stub. The commands and the SQL are those of this repository; the dimension-change migration is a template that was not run.

## When

- The embedder's `model()` string changes (another provider, another model, another version of the fake).
- `EMBEDDING_DIMENSIONS` changes. This is a schema change, not only a re-embed: see "A change of dimension".
- The text that represents a row changes (`ListingEmbeddingText`, the chunker's `knowledge.chunking.size` and `overlap`).
- The translator's model changes (the translations are stale, and so are their embeddings).
- The HNSW parameters change (`vector.pgvector.hnsw.m`, `ef_construction`): the index is rebuilt, the vectors are not.
- After mass deletes or rolled-back work on a table with an HNSW index: vacuum (below). No re-embed is needed for that.

## What invalidates what

| Data | Stale when | Command that refreshes it |
|---|---|---|
| `listings.embedding` | `embedding_hash` (SHA-256 of the embedder's model string, a newline and the listing text) differs from the current one: a new model or a new text | `make embed ARGS="--sync"`; `--all` redoes the current ones too |
| `listing_translations` text | `source_hash` or `translator_model` differs | `make translate ARGS="--language=fr --sync"` and `--language=es`; `--all` translates again |
| `listing_translations.embedding` | its `embedding_hash` differs (a new embedder model, or a new translation) | the same command: it re-embeds a translation that is current but whose embedding is stale, without translating again |
| `document_chunks` | the document's `content_hash` or `chunked_with` (`size:overlap`) differs: the document is cut again | `make index-docs`; `--all` cuts and embeds everything again |
| `document_chunks.embedding` | its `embedding_hash` differs | the same command |

So a new embedder model needs no flag: the hashes differ, and every command above picks the rows up. `--all` is for a case the hash cannot see.

## A change of dimension

The three vector columns (`listings.embedding`, `listing_translations.embedding`, `document_chunks.embedding`) are created as `vector(N)` with the value `EMBEDDING_DIMENSIONS` had when their migrations ran, and each has an HNSW index (`listings_embedding_hnsw`, `listing_translations_embedding_hnsw`, `document_chunks_embedding_hnsw`). Setting the variable alone changes the vectors the embedder produces, not the columns: the next write of a vector fails on the dimension.

1. Write a new migration (never edit an old one). For each of the three tables, in this order, which is the template and was not run:

   ```sql
   DROP INDEX IF EXISTS listings_embedding_hnsw;
   UPDATE listings SET embedding = NULL, embedding_model = NULL, embedding_hash = NULL, embedded_at = NULL;
   ALTER TABLE listings ALTER COLUMN embedding TYPE vector(768);
   CREATE INDEX listings_embedding_hnsw ON listings USING hnsw (embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);
   ```

   The vectors are cleared first because a stored vector of the old dimension cannot be cast to the new one. `768` and the HNSW parameters are placeholders: take the parameters from `config/vector.php`, as the original migrations do. Building the index on empty columns is cheap; building it after the re-embed is the alternative (a faster load, no index scan meanwhile).
2. Deploy the new `EMBEDDING_DIMENSIONS` and the new `EMBEDDING_PROVIDER` together with the migration, in the committed environment file of the environment. The test environment too: the test database is built from the same migrations.
3. Run `migrate`, then re-embed (below).

Until the re-embed has finished, the rows without a vector are not found by `mode=vector`, and the vector list of `hybrid` is shorter; full-text still answers. That is read from the code and the null columns, not measured: plan the window, or run the re-embed before switching traffic.

## Re-embed

```sh
make embed ARGS="--sync"                       # listings
make translate ARGS="--language=fr --sync"     # translations: fr, then es
make translate ARGS="--language=es --sync"
make index-docs                                # document chunks
```

Each is idempotent: a second run reports `unchanged` and writes nothing, and an interrupted run continues where the hashes say it stopped. Without `--sync` the batches are queued and need a worker. In a deployed environment run them as one-off tasks of the same image.

## Rebuild the HNSW index

Needed when the index is damaged or bloated, or when `m` or `ef_construction` change.

```sh
docker exec car_agent-postgres-1 sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "REINDEX INDEX CONCURRENTLY listings_embedding_hnsw"'
```

`REINDEX` keeps the options the index was created with. To change `m` or `ef_construction`, drop the index and create it with the new `WITH (...)` in a migration, as above. The build time and the size on 20000 vectors are in [../vector-search.md](../vector-search.md); the cost grows with the rows, and a build takes memory (`maintenance_work_mem`). Search recall depends on the build (the retrieval documents measure a spread between builds): measure again after a rebuild.

## Vacuum after mass deletes or rollbacks

Found in this project, in the test suite (`tests/Pest.php`): the entries that rolled-back rows leave in an HNSW index stay there until `VACUUM`, and a vector search can then miss live rows: an empty or short result, whatever `hnsw.ef_search` and `hnsw.iterative_scan` say. Whether the planner uses the index at all depends on statistics that autovacuum rewrites, so the failure appeared intermittently.

After anything that deletes or replaces many rows, vacuum the tables with an HNSW index:

```sh
docker exec car_agent-postgres-1 sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "VACUUM (ANALYZE) listings" -c "VACUUM (ANALYZE) listing_translations" -c "VACUUM (ANALYZE) document_chunks"'
```

That means after `make seed` and `make seed-docs` (they delete and rewrite), after a failed or interrupted re-embed that rolled back batches, and, as a precaution that is reasoning and not a measurement, after a re-embed of every row, which writes a new row version per row. `VACUUM` takes no exclusive lock on the table. Dead rows can be seen with `SELECT relname, n_dead_tup FROM pg_stat_user_tables`.

## Verify

1. Nothing is stale and nothing is missing:

   ```sh
   docker exec car_agent-postgres-1 sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Atc "SELECT embedding_model, count(*) FROM listings GROUP BY 1" -c "SELECT embedding_model, count(*) FROM listing_translations GROUP BY 1" -c "SELECT embedding_model, count(*) FROM document_chunks GROUP BY 1"'
   ```

   One model per table, the new one, and no `NULL` group (a row whose text yields an all-zero vector is stored without a vector but with its hash: `listings:embed` logs those as `empty`).
2. Run the retrieval evals, which measure what the numbers are for:

   ```sh
   make retrieval-eval ARGS="--lang=all"          # English, French and Spanish
   make rag-eval                                  # dealer documents
   ```

   Compare with the tables in [../retrieval-eval.md](../retrieval-eval.md) and [../rag.md](../rag.md). With the same embedder the quality columns repeat; with a new one a change is the point of the exercise, and a drop in the full-text rows (which do not depend on vectors) means something else broke. The vector and hybrid rows vary between index builds, so read the difference against the spread those documents state, not as an exact match.
3. A search through the API, `mode=vector` and the default `hybrid`, returns hits with a `score` ([../vector-search.md](../vector-search.md)).

## What is safe

- Running a command twice, or after an interruption: hashes decide, nothing is redone for a current row.
- Searching while it runs: rows still on the old vector are searched with it. During a change of dimension they have no vector at all (above).
- `REINDEX INDEX CONCURRENTLY` and `VACUUM (ANALYZE)` do not block reads or writes; both are slow on a large table.

## What is not

- Setting `EMBEDDING_DIMENSIONS` and not migrating the columns: writes fail.
- Mixing models in one table: cosine scores of vectors from two models are not comparable, so a search over a half-migrated table ranks nonsense. Finish the re-embed, or search with `mode=fulltext` meanwhile.
- Editing an old migration to change the dimension: databases that already ran it keep `vector(256)`.
