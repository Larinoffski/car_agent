# 0061. Listing text is translated at write time and searched in the language of the query

## Status

Accepted

## Date

2026-11-29

## Context

Listings are written in English. Users should be able to search them, and the agent to answer, in French and Spanish too. Searching is the expensive, user-facing path (it runs the embedder and an index scan on every call, ADR 0045); writing a listing is rare. The data is also what the full-text index needs: PostgreSQL stems with the text search configuration of a language, so French words are only matched well by the `french` configuration, Spanish ones by `spanish`.

## Decision

Translate the title and description of every listing into each target language (French, Spanish) **when the listing is written** (a backfill command, `listings:translate`, idempotent by hash, as `listings:embed` is, ADR 0043), store the translation in its own table `listing_translations` (one row per listing and language: the text, the hash of the source text and translator model, a generated `tsvector` built with the configuration of the row's language, an embedding with model and hash), and **search in the language of the query**: `lang=en` searches `listings` as before, `lang=fr` or `lang=es` searches the translation rows of that language, with the same three modes, the same `PostgresRankedSearch` (the translation table is the source, `listings` is joined for the filters and the `active` rule) and the same Reciprocal Rank Fusion. The response says which language was searched and a hit carries the translation next to the English original. A listing without a translation is not found by a search in that language.

One generated column serves both languages (the text search configuration is chosen per row from `language` by a `CASE` over `regconfig` constants, which PostgreSQL accepts because `to_tsvector(regconfig, text)` is immutable); one GIN and one HNSW index; the languages are the enum `App\Shared\Translation\Language`. The English rows are not touched. Dealer documents (the Knowledge module) stay English-only in this stage: no translation and no language column there.

## Alternatives considered

- **Translate the query to English at read time and search the English index.** One index, nothing stored. Rejected: it puts a translation call (a network round trip and a cost with a real provider, or a glossary lookup with the mock) on every search, which is the path that is rate limited and latency sensitive; it searches French intent through an English rendering of it, losing the language's own stemming and word forms; and a wrong query translation cannot be seen or fixed afterwards, while a stored translation can be inspected, corrected and re-run. It would also make the cross-language measurement here meaningless: with a mock translator the query would be translated word by word on the way in as well.
- **A multilingual embedding model and a single index.** A real multilingual embedder puts "berline avec sièges chauffants" and "sedan with heated seats" close together in one vector space, so no translation, no second table and no language filter are needed, and a listing in any language is found by a query in any other. **This is the realistic production choice once a real multilingual embedder is available**, and the reason is the one this stage measures: with a lexical embedder, as here (`FakeEmbedder`, feature hashing of words), there is no shared space, so the cross-language baseline scores 0.14 to 0.19 overall (hybrid recall@10: 0.188 French, 0.148 Spanish), almost all from the `keyword` class because make and model names are the same in every language, and about zero for the classes that need words (docs/retrieval-eval.md), and only translation makes a French query find English text. It is not chosen now because the stack has no real embedder and no provider key (ADR 0022: the default needs no service). What would change with one: `EMBEDDING_PROVIDER` selects the multilingual model, `listings.embedding` is re-embedded (`listings:embed --all`), the vector and hybrid list of every language would read `listings.embedding` with no language join; the French and Spanish tables would shrink to what full-text search still needs (a French or Spanish `tsvector` of translated text, because the stemmers are per language and a multilingual embedder does not replace keyword matching), or be dropped if a multilingual full-text approach is acceptable; the golden sets of this stage would measure the gain directly (the cross-language baseline should stop being near zero).
- **A column per language on `listings`.** Fewer tables. Rejected: each language adds columns (text, tsvector, embedding, model, hash) to the hot table and a migration per language; a row per language keeps `listings` the English source of truth and makes a language data, not schema, apart from its text search configuration.
- **A partial HNSW and GIN index per language.** Rejected for now: a partial index is used only when the language is a literal in the query, and one index with a filter on `language` is what the queries use. Measured on the local data (docs/multilingual.md): the unfiltered French search uses the HNSW index in 3.5 ms; with a selective filter the planner leaves it and reads the matching listings exactly in about 11 ms. Revisit if the table grows far beyond 40000 rows or the filters change.
- **An observer that translates on every write.** Rejected, as for embeddings (ADR 0043): a provider call inside the request or a queue job per write is a hidden cost; the backfill is explicit and hash-guarded.

## Consequences

- Searching in French or Spanish costs what an English search costs, plus a join to `listings` for the filters and the active rule (measured in docs/retrieval-eval.md: about twice the English latency on this data).
- Storage grows by a row per listing and language (text, a tsvector and a 256-dimension vector).
- A translation is stale until `listings:translate` runs again after an edit of a listing, a glossary or an embedder change; the command prints how many listings have none.
- The quality of French and Spanish search is bounded by the translator. With the glossary stand-in (ADR 0062) it measures the pipeline, not translation quality.
- Dealer documents cannot be searched in French or Spanish; a question in those languages is matched against English text.
- **The French and Spanish measurements are favoured.** The French and Spanish golden queries were written from the glossary's own phrases, so an `attribute_feature` or `filtered` query matches the translated text verbatim; a real translator would word things differently. The numbers show that the pipeline works, not how well it translates, and are not comparable query by query with the English set (docs/retrieval-eval.md).
