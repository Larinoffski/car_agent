# English, French and Spanish

Listing search and the agent's answers work in English, French and Spanish. Decisions: ADR 0061 (translate at write time, search in the language of the query), 0062 (the `Translator` swap point and its glossary stand-in), 0063 (the language detector). Quality numbers: [retrieval-eval.md](retrieval-eval.md).

**The translator is a mock.** The default `Translator` (`TRANSLATION_PROVIDER=glossary`) is `GlossaryTranslator`: it replaces words and phrases from a committed English to French and English to Spanish glossary and keeps everything it does not know. Its output is **not fluent French or Spanish** (no grammar: articles and adjectives do not agree, "un berline", word order stays English where the glossary has no phrase). It exists so that the pipeline, French and Spanish full-text search and cross-language retrieval can run and be measured offline, with no provider and no key. No real translation provider is wired; `TRANSLATION_PROVIDER=llm` is a stub that throws. Everything below that says "translation" means the output of this mock until a real driver exists.

## The pipeline

```
listings (English, the source of truth)
   | make translate ARGS="--language=fr --sync"        (also: --language=es)
   v
listing_translations (one row per listing and language)
   title, description translated; search_vector (generated, the language's own text search configuration);
   embedding (the Embedder of the stack), model and hash of both
   ^
   | GET /api/v1/listings/search?lang=fr   /   searchListings(lang: FR)
   the query is searched in its own language, in the translations of that language
```

- **Translate at write time.** `listings:translate` runs the job `TranslateListings` per batch: it translates the title and the description, embeds the translation in the same pass (`Embedder`, the same model as the English vectors) and stores both. The English rows are never written (they are read, nothing more).
- **Search in the language of the query.** `lang=en` (default) searches `listings` exactly as before. `lang=fr` or `lang=es` searches the translation rows of that language with the same three modes (`fulltext`, `vector`, `hybrid`), through the same `PostgresRankedSearch` as the English search (one copy of the fusion SQL) with `listing_translations` as the source and `listings` joined for the filters and the rule that only `active` listings are returned. A hit is the English listing (its own `title` and `description` unchanged) with the translation that matched next to it (`translation: {language, title, description}`).
- **The queries are not translated.** A French query is matched against French text. The alternative (translate the query to English at read time) and the realistic production alternative (a multilingual embedding model with one index) are weighed in ADR 0061.

## Languages

`App\Shared\Translation\Language` (`en`, `fr`, `es`) is the one place that lists them. `en` is the language of the data (`isSource()`); `Language::targets()` are `fr` and `es`; `textSearchConfig()` gives PostgreSQL's `english`, `french` or `spanish`. Adding a language means: a case here, a glossary file in `config/translation.php`, a text search configuration in a new migration (below), and a golden set.

## Storage

Migration `2026_11_29_100000_create_listing_translations_table.php`; model `ListingTranslation`.

| Column | Notes |
|---|---|
| `id`, `listing_id` | FK to `listings`, cascade on delete; unique with `language` (so there is an index on `listing_id`) |
| `language` | `fr` or `es` |
| `title`, `description` | the translation |
| `source_hash` | SHA-256 over the translator model string and the English title and description it came from |
| `translator_model` | `glossary-en-fr-<hash of the glossary>`, `glossary-en-es-<...>` |
| `search_vector` | generated, `tsvector`; GIN index `listing_translations_search_vector_gin` |
| `embedding`, `embedding_model`, `embedding_hash`, `embedded_at` | `vector(256)` and the conventions of ADR 0043; HNSW index `listing_translations_embedding_hnsw`; registered as the collection `listing_translations` in `config/vector.php` |

**One generated column serves both languages.** `search_vector` is `setweight(to_tsvector(CASE language WHEN 'fr' THEN 'french'::regconfig WHEN 'es' THEN 'spanish'::regconfig ELSE 'simple'::regconfig END, title), 'A') || setweight(to_tsvector(<same CASE>, description), 'C')`. PostgreSQL accepts the `CASE` in a generated column because `to_tsvector(regconfig, text)` is `IMMUTABLE` for any `regconfig` value (only the one-argument form is `STABLE` and refused); this was run, not assumed (a test checks that a row's stems are those of its own language, and that the expression names the configuration of every target language). So there is one column, one GIN index and one HNSW index for both languages; a query filters on `language`. The alternative, a partial index per language, needs the language to be a literal in the query to be used and was not needed here. The configurations are written into the migration (a migration must mean the same thing whenever it runs), so a new language needs a new migration that recreates the column.

The embedded text of a translation is its translated title, `make model year` and its translated description. It does not contain the body type, transmission and fuel words that the English embedding text has (they are columns, not translated), so the vector of a translation knows them only through what the description says (hypothesis in retrieval-eval.md: part of why the vector mode is weaker in French and Spanish than in English).

## Running it

```sh
make artisan CMD="migrate"                          # creates listing_translations
make translate ARGS="--language=fr --sync"          # French; --language=es for Spanish
make translate ARGS="--language=es --sync --batch=500"
make translate ARGS="--language=fr --sync --all"    # translate again what is already current
make translate ARGS="--language=fr"                 # queue the batches (a worker must run: queue:work)
make retrieval-eval ARGS="--lang=all"               # English, French, Spanish and the cross-language baselines
```

`listings:translate {--language=fr} {--batch=200} {--sync} {--all}` prints, like `listings:embed`, `Translated N, re-embedded N, unchanged N, empty N, skipped N. B batches in S s.` and then `Without a French translation: N of M listings.` (the untranslated count, see below).

- **Idempotent by hash.** A listing whose translation has the `source_hash` of its current text and the current translator model is not sent to the translator and not written; if its embedding hash also matches, nothing is touched (tests pin zero translate calls and zero writes on a second run; on the local database the second run of 20000 listings printed `unchanged 20000` in 1 s). A change of the English title or description changes the source hash, so the next run translates that listing again; a change of the glossary changes the model string of that language only; a change of the embedder model re-embeds the translations without translating them (`re-embedded`). `--all` translates everything again.
- **Same three-step shape as `EmbedListings`:** read without a lock, translate and embed outside any transaction, then one short transaction that locks the listings with `SKIP LOCKED` and writes a result only if the listing still hashes to what was translated (`skipped` counts the rest; run again).
- **A translation goes stale until the command runs again.** There is no observer (as for embeddings, ADR 0043): after an edit of a listing the old translation is still searched until `listings:translate` is run. `make seed` truncates `listing_translations` with the listings.

## What a search does not find

A listing without a translation row in the language is not in the index of that language, so a French or Spanish search never returns it. `listings:translate` prints how many listings that is, and `listings:retrieval-eval` prints it for the active ones. After a full run it is 0.

## One index for both languages: what was measured

`listing_translations` has one HNSW index for both languages, and every query filters on `t.language` and on listing columns through a join to `listings`. `EXPLAIN (ANALYZE, BUFFERS)` on the local database (40000 translations, 20000 listings, 17929 active) for the SQL of `PostgresRankedSearch::vector()` with a French query vector, inside one transaction with `hnsw.ef_search = 40` and `hnsw.iterative_scan = relaxed_order` set as the app sets them (`config/vector.php`), `LIMIT 10`:

| Query | Plan | Rows removed by filter | Execution |
|---|---|---|---|
| French, no filter beyond `status = 'active'` | `Index Scan using listing_translations_embedding_hnsw`, `Index Searches: 1` | 1 on `t` (language), 0 on `l` | 3.5 ms |
| French, `make = 'Lexus'` and `body_type = 'sedan'` (216 listings) | HNSW index not used: `Seq Scan on listings l` (`Rows Removed by Filter: 19784`), then `Index Scan using listing_translations_listing_id_language_unique` 216 times, top-N sort | 19784 on `l` | 10.7 to 12.5 ms (two runs) |
| French, `body_type = 'sedan'` only (3873 active listings) | `Index Scan using listing_translations_embedding_hnsw`, `Index Searches: 1` | 2 on `t`, 1 on `l` (across 96 probes) | 8.1 ms |

Reading: without a filter, and with a filter that leaves thousands of rows, the search uses the shared HNSW index and the language filter removed only one or two rows, so one index for two languages cost nothing visible at this size. With a selective filter the planner does not use the index at all and computes the distance of every matching translation, which is exact and took about 11 ms here; that is a statement about 40000 rows and one machine, and says nothing about how it scales or about the iterative scan, which these plans did not need to use.

## The glossary

`resources/translation/glossary-en-fr.json` and `glossary-en-es.json`, one object `entries` of lowercase English word or phrase to its translation, 362 entries each, built from the vocabulary of the listing seeder (`DescriptionWriter` body labels, fuel texts, use-case, feature, condition and closing sentences, the openings, and the words of the trims). Most sentences of the seeder are a phrase in the glossary, so they come out in better order than word by word would give; the rest is words. The longest entry that starts at a word wins, a phrase is matched only across white space (not across a comma or full stop), unknown tokens (makes, models, numbers) are kept, and a source that starts with a capital letter gives a translation that does.

Coverage, measured: the share of the word tokens that contain a letter, in the titles and descriptions of the 20000 listings of the local database, that an entry translated (makes and models are names and are left out of both counts; numbers are not words):

| Language | Titles and descriptions | Descriptions only |
|---|---|---|
| French | 712684 of 725910 tokens, 98.18 % | 699297 of 705910, 99.06 % |
| Spanish | 712684 of 725910 tokens, 98.18 % | 699297 of 705910, 99.06 % |

The two glossaries have the same keys, so the figures are equal. What is left is the trim codes `LX`, `EX`, `SE` (names, not translated). 100 % coverage of the vocabulary says nothing about the quality of the French or Spanish: the entries were written by hand to be plausible, not checked by a translator. A test (`tests/Unit/Shared/GlossaryCoverageTest.php`) keeps the share of 2000 generated listings above 98 % in both languages, so a new sentence in the seeder without an entry fails it.

## Language detection (agent)

`App\Modules\Agent\Language\LanguageDetector::detect($text)` returns `en`, `fr` or `es` (ADR 0063). **It is a heuristic**, not language identification: it counts the words of the text that are in a short stop-word and car-word list of each language, and the letters and marks only one language has (`ñ ¿ ¡ á í ó ú` for Spanish, `à â è ê ë î ï ô û ù ç œ` for French; `é` counts for neither). The highest score wins. When it is unsure it returns **English**: no point at all, or a tie for first place. Known confusions, with what the tests pin:

- A French or Spanish query whose words are not in the lists reads as English (`hybride` alone gives `en`; so does `Toyota RAV4 2019`).
- French against Spanish: the words both languages share (`la`, `un`, `de`, `en`, `a`, `me`, `no`) are in no list, and a text with the same number of points for both (`la voiture busco`) gives English, not a guess between the two.
- A name with a diacritic tips a text without a stop word: `Citroën C3` reads as French.
- Mixed text is decided by counting: `show me un coche` has one English and one Spanish point and gives English.
- Any other language is English, French or Spanish to it, never "unknown".

It is used for three things: the default `language` of `search_listings` (below), the language of the fallback answer, and the language the rule-based stand-in model passes to the tool.

## The agent

- `search_listings` has an optional `language` argument (`en`, `fr`, `es`). When the model leaves it out, the tool detects the language of the `query` the model wrote (the model usually writes the query in the language of the user; the prompt says to). The tool result says which language was searched (`"language": "fr"`), so the model sees it. The search is `ListingSearch::search(Hybrid, ..., $language)`.
- `AgentLoop::fallbackAnswer($language)` is the fixed answer when a limit, a provider error or an empty reply ends a run: English (`FALLBACK_ANSWER`), French and Spanish, chosen by detecting the language of the user's message. Everything else the user reads in French or Spanish is written by the model.
- The system prompt is `agent-v3`: it says to answer in the language of the user (English, French or Spanish) and to write the search query in that language and set `language`.
- `RuleBasedLlmClient` (a mock) passes the detected language to `search_listings` when it is not English; its answer text stays English.
- Evals: a French and a Spanish question searched in their language, a `language` set by the model, an English question unaffected, and the fallback answer in French and in Spanish (`tests/Fixtures/llm/`, `docs/agent.md`).

## Limits

- **Dealer documents are English-only in this stage.** `search_docs` and the Knowledge module have no translation and no language column; a French or Spanish question about a warranty is matched against English text. Not done here on purpose.
- The translations come from a mock (above); search quality in French and Spanish on this data is a measurement of the pipeline and of a lexical embedder, not of translation quality.
- The tools show the model the English title of a listing, not the translated one; the answer is written by the model in the language of the user.
- A French or Spanish query without a translation for a listing cannot find it, and a stale translation is searched until the command runs again (above).
