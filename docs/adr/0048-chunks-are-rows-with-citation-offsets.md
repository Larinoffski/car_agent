# 0048. Document chunks are rows of their own table with character offsets, and a document records how its chunks were cut

## Status

Accepted

## Date

2026-11-27

## Context

Retrieval over dealer documents (docs/rag.md) must return passages with citations that can be checked, rank passages by full-text and by embedding, and refresh embeddings when a document or the embedding model changes without redoing work that is still valid. A document is 2300 to 3200 characters in the seeded corpus; a passage is a few hundred.

## Decision

- `dealer_documents` holds the document (`dealer_id` FK with cascade, indexed; `topic`, `title`, `body`) and, written by the indexer, `content_hash` (SHA-256 of the body the current chunks were cut from) and `chunked_with` (`size:overlap`). Both are null until the document is indexed.
- `document_chunks` holds one row per chunk: `document_id` (FK, cascade on delete: a chunk has no life without its document), `position`, `content`, `start_offset`, `end_offset`, the embedding columns of ADR 0043 (`embedding vector(256)`, `embedding_model`, `embedding_hash`, `embedded_at`) and a generated `search_vector` over `content` with the configuration written into the migration (ADR 0046), with an HNSW and a GIN index. `(document_id, position)` is unique and serves as the index on `document_id`. The collection `document_chunks` is registered in `config/vector.php`.
- Offsets are in characters (code points), not bytes: `start_offset` from 0, `end_offset` exclusive, so `mb_substr($body, $start, $end - $start) === $content` in PHP and `substr(body, start_offset + 1, end_offset - start_offset) = content` in PostgreSQL. Tests check both, with multi-byte text. A check constraint keeps `0 <= start_offset < end_offset`.
- `DocumentIndexer` (`knowledge:index`) is idempotent by hash at two levels. A document is cut again only when the SHA-256 of its body (computed from the body itself, so an edit made directly in the database is noticed) or its `chunked_with` differs from what it recorded. The chunks of a changed document are replaced in one transaction (delete, insert, record), so a reader sees the old chunks or the new ones. A chunk is embedded only when no stored vector has the same text and model (`EmbeddingHash::of(model, content)`, shared with listings): a new chunk takes the vector of an old chunk with the same text, and a new model re-embeds every chunk without cutting the documents again.
- Embedding happens outside any lock, as in `EmbedListings`: rows are read without a lock, texts are embedded, and one short transaction then locks the document with `FOR UPDATE SKIP LOCKED`, checks that its body still hashes to what was cut, and writes. A locked, deleted or edited-meanwhile document is counted as skipped and picked up by the next run.
- There is no observer: indexing is a command, as for listings (ADR 0043).

## Alternatives considered

- Chunks as an array or JSON on the document: no second table, but no index on them, no per-chunk embedding and no generated tsvector.
- Offsets only, text computed from the body when read: the text would be stored once, but `search_vector` and the embedding need the text at write time, and every read would slice a body.
- Byte offsets: cheaper to compute in PHP, but PostgreSQL `substr` counts characters, so one definition would need two conversions; characters work in both.
- Embeddings in a separate table: rejected for the reason of ADR 0043.
- Hash only on the document and re-embed all its chunks on any change: simpler, and the cost is every chunk of a document embedded again after a one-word edit; measured here, a one-phrase edit of a document of 5 chunks (800:100) re-embedded one chunk and reused four.

## Consequences

An edit of a body takes effect at the next `knowledge:index`; between them the chunks describe the old text. A chunk whose text has no word tokens (an all-zero embedding, which the store rejects) is stored without an embedding and tried again on every run, as for listings. The vector dimension is fixed in the column type (ADR 0043). Filters by dealer and topic need a join from the chunk to its document. `listings:seed` truncates the documents with the dealers (the foreign key demands it), which makes the seeder of one module name the tables of another.
