# Architecture

## Context

The project is the back end of a car-listings assistant: a public read API over listings (filters, full-text, vector and hybrid search in English, French and Spanish), retrieval over dealer documents with citations, and a chat agent that answers with tools and can propose a request to a dealer, which becomes a lead only when the user confirms it. A confirmed lead is announced through a transactional outbox and delivered to the dealer by an idempotent consumer. Everything runs in Docker; PostgreSQL with pgvector holds the data, the vectors and the full-text indexes. No real model, embedder, translator or mail transport is wired in: the stand-ins are listed in the [README](../README.md#what-is-real-and-what-is-a-stand-in).

## Components

```
            browser / curl
                 │  :8080
                 ▼
┌──────────────────────────┐  APP_RUNTIME=fpm: FastCGI :9000  ┌─────────────────────────┐
│ nginx                    │ ───────────────────────────────▶ │ app                     │
│ HTTP in, one conf per    │  APP_RUNTIME=frankenphp:         │ php-fpm, or Octane on   │
│ runtime                  │  HTTP proxy :8000                │ FrankenPHP; Laravel,    │
└──────────────────────────┘                                  │ code in /var/www/html   │
                                                              └────────────┬────────────┘
                                                                           │ :5432
                                                                           ▼
                                                              ┌─────────────────────────┐
                                                              │ postgres + pgvector     │
                                                              └─────────────────────────┘
         (local only) swagger-ui :8081 reads openapi/openapi.yaml
```

| Service | Image | Role |
|---|---|---|
| `nginx` | `nginx` | Terminates HTTP and forwards every request to `app`: over FastCGI to the Laravel front controller for `fpm`, as an HTTP reverse proxy to Octane for `frankenphp`. The shared server block is `docker/nginx/default.conf`; it includes the runtime part, `docker/nginx/runtime/${APP_RUNTIME}.conf`. Holds no application code. |
| `app` | `docker/php/Dockerfile` | Laravel under php-fpm (`APP_RUNTIME=fpm`, default) or under Laravel Octane on FrankenPHP (`APP_RUNTIME=frankenphp`). The `dev` target mounts code from the host; the `prod` target bakes it into the image. |
| `postgres` | `pgvector/pgvector` | Primary database and default vector store (ADR 0004). |
| `swagger-ui` | `swaggerapi/swagger-ui` | Local only: renders the API contract from `openapi/openapi.yaml`. |
| `redis` | `redis` | Local, profile `redis`: queue, cache and sessions when selected (ADR 0034). |
| `horizon` | `docker/php/Dockerfile` | Local, profile `redis`: Laravel Horizon, the worker for `QUEUE_CONNECTION=redis`; same build and environment as `app`. |
| `scheduler` | `docker/php/Dockerfile` | Local, profile `scheduler`: `php artisan schedule:work`, which runs the scheduled commands of `routes/console.php` (the outbox relay every minute; `conversations:purge` and `events:prune` daily); same build and environment as `app`. |
| `rabbitmq` | `rabbitmq` | Local, profile `rabbitmq`: broker for `EVENT_BUS_DRIVER=rabbitmq` (the outbox relay publishes to it and `leads:notify-dealer` consumes from it, [events.md](events.md)); management UI on 127.0.0.1:15673. |
| `consumer` | `docker/php/Dockerfile` | Local, profile `rabbitmq`: `php artisan leads:notify-dealer` with `EVENT_BUS_DRIVER=rabbitmq` in its own environment block and `restart: unless-stopped`, because the consumer exits when the broker connection is lost (ADR 0069). |

## Images

`docker/php/Dockerfile`, multi-stage; compose selects the target by `APP_RUNTIME` and environment.

```
      base-nts  (PHP, extensions, php.ini, fpm.conf)       base-zts  (FrankenPHP image, extensions, php.ini)
      ┌───┴────────────────┐                               ┌───┴────────────────────┐
      ▼                    ▼                               ▼                        ▼
  fpm-dev               fpm-prod                   frankenphp-dev            frankenphp-prod
```

| | `*-dev` (local, test) | `*-prod` (staging, production) |
|---|---|---|
| Code | mounted from host | in the image with `vendor` |
| Tooling | Xdebug, Composer | no Composer, OPcache without timestamp checks |
| User | the host user's uid and gid, set by the compose overlay (ADR 0035) | `www-data` (the image owns its code) |
| `frankenphp-*` | `octane:start --max-requests=1` (ADR 0030) | `octane:start` |

The ZTS base comes from the official FrankenPHP image (ADR 0029).

## Environments

`make <target> ENV=<env>` runs `compose.yaml` + `compose.<env>.yaml`.

```
compose.yaml          app, nginx, postgres (healthcheck, pgdata volume, init.sql: vector extension, test database)
  + compose.local.yaml        dev target, code mount, ports on 127.0.0.1, Xdebug switch, swagger-ui,
                              optional services behind profiles (redis, horizon, scheduler, rabbitmq, consumer)
  + compose.test.yaml         dev target, code mount, no ports; CI uses it too
  + compose.staging.yaml      prod target
  + compose.production.yaml   prod target
```

| Port (local) | Service |
|---|---|
| 8080 | nginx |
| 8081 | swagger-ui |
| 5432 | postgres |

Dev containers: `app`, `horizon`, `scheduler` and `consumer` run as `${HOST_UID}:${HOST_GID}`, exported by the Makefile from `id -u` and `id -g`, so the files they write into the mounted checkout belong to the host user (ADR 0035). The dev targets set `COMPOSER_HOME=/tmp/composer` and, for FrankenPHP, make `/data` and `/config` writable for that uid. This is why `docker compose` must be called through `make`.

Smoke check: `make smoke` runs `curl` in the `nginx` container against `http://127.0.0.1/up`, so the request goes through nginx and needs no published port; it fails unless the status is 200. CI job `smoke` of `.github/workflows/ci.yml` runs it for both runtimes with `ENV=test`.

Readiness: `GET /up` is 200 once the framework boots, whatever the state of the database. `make artisan CMD=app:ready` (`App\Shared\Console\ReadinessCommand`) also checks that the database answers, that no migration is pending, that the `vector` extension is installed and that the configured drivers resolve (an unknown driver name, or `LLM_PROVIDER=rule_based` in production; a failure prints the exception class, not its message). It prints the implementation class bound to each swap point (the model client without its tracing and retry decorators). Implementations that stand in for a real one implement the marker `App\Shared\StandIn` (`FakeLlmClient`, `RuleBasedLlmClient`, `FakeEmbedder`, `GlossaryTranslator`, `LogEventBus`); in `staging` and `production` a bound stand-in is a problem and the exit code is non-zero, unless `--allow-stand-ins` is given. It exits non-zero with a line per problem. Nothing calls it automatically: a deploy runs it after the migrations.

Xdebug: off by default, `make up XDEBUG_MODE=debug` turns it on.

Runtime: `fpm` by default, from `APP_RUNTIME` in the committed env file of the environment. A variable on the make command line overrides it without editing the file: `make build up APP_RUNTIME=frankenphp`. Pass it to every `make` call that builds or recreates containers (`build`, `up`); `make test` and `make lint` do not depend on it.

Tests: `make test` runs Pest in the `app` container of the running stack (the agent evals are a separate group, `make evals`, ADR 0056). Locally that is the `local` stack with the settings in `phpunit.xml` switching the application to `testing` and to the `car_agent_test` database in the same Postgres container (ADR 0006); CI runs the `test` environment, where that database is the only one.

## Modules

Domain code lives in `app/Modules/<Module>` (ADR 0036); `app/Shared` holds the swap-point contracts.

| Module | Contents |
|---|---|
| `Listings` | Models `Dealer` and `Listing`, enums (`BodyType`, `Transmission`, `FuelType`, `ListingStatus`, `ListingSort`), `Http` (`ListingController`, `ListingSearchController`, `ListingIndexRequest`, `ListingSearchRequest`, `ListingResource`, `ListingSearchHitResource`, `DealerResource`), `Seeding` (catalogue, generator, seeder), the `listings:seed`, `listings:embed` and `listings:vector-benchmark` commands, `Embedding` (`ListingEmbeddingText`, `EmbeddingBatchResult`), `Translation` (`ListingTranslationText`, `TranslationBatchResult`), `Jobs` (`EmbedListings`, `TranslateListings`), the `listings:translate` command, model `ListingTranslation`, `Search` (`ListingSearch`, the entry point; `ListingFullTextSearch`, `ListingVectorSearch`, `ListingHybridSearch`, `FullTextQuery`, `ListingSearchFilters`, `ListingHitLoader`, `ListingSearchHit`, and for French and Spanish `ListingTranslationSearch`, `ListingTranslationHitLoader`), `Retrieval` (golden set, relevance rules, `RetrievalMetrics`), the `listings:retrieval-eval` command, `ListingsServiceProvider`. |
| `Knowledge` | Models `DealerDocument` and `DocumentChunk`, enums `DocumentTopic` and `RetrievalMode`, `Chunking` (`Chunker`, `Chunk`), `Indexing` (`DocumentIndexer`, `IndexResult`), `Retrieval` (`Retriever`, `Passage`, `Citation`; the golden set, `RelevantPassages`, `RetrievalEvaluation`, `ChanceBaseline`), `Seeding` (`DocumentGenerator`, `PolicyTexts`, `DocumentSeeder`), `Http` (`KnowledgeSearchController`, `KnowledgeSearchRequest`, `PassageResource`), the `knowledge:seed`, `knowledge:index` and `knowledge:retrieval-eval` commands, `KnowledgeServiceProvider`. It refers to the `Dealer` model of `Listings` and to nothing else of it. |
| `Agent` | The agent loop, its tools, stored conversations and the chat API (ADR 0053 to 0059): `Language` (`LanguageDetector`, ADR 0063), `Loop` (`AgentLoop`, `AgentResult`, `StopCause`, `AgentSettings`, `SystemPrompt`, `RunState`), `Tools` (`Tool`, `ToolResult`, `PendingActionProposal`, `SeesEvidence`, `ToolRegistry`, `ToolExecutor`, `ToolCall`, `InputValidator`, `ToolOutput`, `SearchListingsTool`, `GetListingTool`, `CompareListingsTool`, `SearchDocsTool`, `CreateDealerLeadTool`), `Conversation` (`ConversationService`, `ConversationCostGuard`, `PendingActionService`, `HistoryWindow`, `MessageCodec`, models `Conversation`, `ConversationTurn`, `ConversationMessage`, `ConversationToolCall`, `PendingAction`), `Http` (`ChatController`, `ChatActionController`, `ChatRequest`), `Llm` (`RuleBasedLlmClient`), `Judge` (`AnswerJudge`, ADR 0067), `Answer` (`FinalAnswerSchema`, `FinalAnswer`, `Grounding`), `AgentServiceProvider`. It uses `ListingSearch` and the `Listing` model of `Listings`, `Retriever` and `Citation` of `Knowledge`, and `LlmClient` of `app/Shared`, and it creates a `Lead` of `Leads` when the user confirms. |
| `Leads` | Model `Lead` and enum `LeadStatus` (`new`, `sent`, `closed`), `Locking` (`LeadLocks`, `LeadLocksBusy`: the global lock order, ADR 0071), `Actions` (`MarkListingSold`, `CloseStaleLeads`) and the `listings:mark-sold` and `leads:close-stale` commands, `Events\LeadCreated` (the event name and its identifier-only payload), `Notification\NotifyDealer` (the idempotent handler of `lead.created`), `Mail\LeadNotification`, the `leads:notify-dealer` command, `LeadsServiceProvider`. A lead is created by `PendingActionService::confirm` of `Agent` and nowhere else (ADR 0058), which writes its `lead.created` event to the outbox in the same transaction (ADR 0068). |

`app/Shared` also holds what more than one module needs (ADR 0051): `Embedding` (`Embedder`, `FakeEmbedder`, `EmbeddingHash`, `BatchEmbedding`, `QueryVector`), `Search` (`PostgresRankedSearch` with `SearchSource`, `FullTextQuery`, `EqualityFilters`), `Translation` (`Translator`, `GlossaryTranslator`, `LlmTranslator`, `Language`, ADR 0061 and 0062), `Retrieval\RetrievalMetrics`, `Http\RejectsUnsafeText`, `Outbox` (`Outbox`, `OutboxRelay`, the `outbox:relay` command, ADR 0068) and `Events` (the `EventBus` contract with `LogEventBus` and `RabbitMqEventBus`; the consumer side: `RabbitMqTopology`, `QueueConsumer`, `QueuePublisher`, `RetryPolicy`, `EventEnvelope`, `DlqReplayer`, the `events:declare-topology` and `events:replay-dlq` commands, ADR 0069), see [events.md](events.md).

Migrations are in `database/migrations`, factories in `database/factories` (`DealerFactory`, `ListingFactory`, `LeadFactory`, `DealerDocumentFactory`).

## Data model

```
dealers 1 ──< listings 1 ──< leads
   │                              ▲
   └──< dealer_documents 1 ──< document_chunks
                                  │ lead_id (unique, nullable)
conversations 1 ──< conversation_turns 1 ──< conversation_messages
      │                      └──────────────< conversation_tool_calls
      └──< pending_actions ───────────────────┘
```

| Table | Columns |
|---|---|
| `dealers` | `id`, `name`, `city`, `province` (`char(2)`), `phone`, `email`, timestamps |
| `listings` | `id`, `dealer_id` (FK, indexed), `make`, `model`, `year` (`smallint`), `mileage_km` (`integer`, `>= 0`), `price_cents` (`bigint`, `>= 0`, ADR 0040), `body_type`, `transmission`, `fuel_type`, `title`, `description` (`text`), `status` (`active` default, `sold`), `embedding` (`vector(256)`, nullable), `embedding_model`, `embedding_hash` (`char(64)`), `embedded_at` (all nullable), `search_vector` (`tsvector`, generated and stored, ADR 0046), timestamps |
| `listing_translations` | `id`, `listing_id` (FK, cascade, unique with `language`), `language` (`fr`, `es`), `title`, `description`, `source_hash` (`char(64)`) and `translator_model`, `search_vector` (generated `tsvector`, the text search configuration chosen per row from `language`: `french` or `spanish`; GIN index), `embedding` (`vector(256)`, nullable, HNSW index), `embedding_model`, `embedding_hash`, `embedded_at`, timestamps. The translation of a listing's title and description at write time (ADR 0061, [multilingual.md](multilingual.md)). |
| `dealer_documents` | `id`, `dealer_id` (FK, indexed), `topic` (`warranty`, `trade_in`, `financing`, `service`, `returns`), `title`, `body` (`text`), `content_hash` (`char(64)`, SHA-256 of the body the chunks were cut from) and `chunked_with` (`size:overlap`), both null until indexed, timestamps |
| `document_chunks` | `id`, `document_id` (FK, cascade, unique with `position`), `position`, `content` (`text`), `start_offset` and `end_offset` (characters into the body, `end` exclusive), `embedding` (`vector(256)`, nullable), `embedding_model`, `embedding_hash` (`char(64)`), `embedded_at` (nullable), `search_vector` (`tsvector`, generated and stored from `content`); HNSW index `document_chunks_embedding_hnsw` and GIN index `document_chunks_search_vector_gin` (ADR 0048) |
| `leads` | `id`, `listing_id` (FK, indexed), `contact_name`, `email`, `phone` (nullable), `message` (nullable), `status` (`new` default, `sent`, `closed`), timestamps |
| `llm_calls` | one row per model call attempt (ADR 0064, [observability.md](observability.md)): `id`, `request_id`, `conversation_id` (FK, `ON DELETE SET NULL`), `turn_position`, `purpose`, `provider`, `model`, `is_fallback`, `attempt`, `input_tokens`, `output_tokens`, `cost_micros` (integer micro-units, null when the model has no price), `latency_ms`, `stop_reason`, `tool_names` (`jsonb`), `error_class`, `error_message` (sanitised), `created_at`; indexes on `created_at`, `conversation_id`, `request_id`. No prompt and no completion. |
| `outbox_events` | domain events written in the transaction of the change (ADR 0068, [events.md](events.md)): `id`, `event_id` (UUID, unique), `name`, `payload` (`jsonb`, identifiers only), `occurred_at`, `published_at` (null until published), `attempts`, `last_error` (sanitised), `next_attempt_at`; partial index on `(next_attempt_at, id)` where `published_at IS NULL` |
| `processed_events` | the events a consumer handled (ADR 0069): `id`, `consumer`, `event_id` (UUID), `processed_at`; unique on `(consumer, event_id)` |
| `conversations` | `id`, `public_id` (UUID, unique: the only credential of a conversation, ADR 0057), `busy_token` and `busy_until` (nullable: the marker of a running turn), timestamps |
| `conversation_turns` | `id`, `conversation_id` (FK), `position` (unique with it), `user_message`, `answer` (`json`), `stop_cause`, `steps`, `input_tokens`, `output_tokens`, timestamps |
| `conversation_messages` | `id`, `conversation_id` (FK), `turn_id` (FK, indexed, nullable), `position` (unique with `conversation_id`), `role`, `content` (`json`: content blocks, key order kept), timestamps |
| `conversation_tool_calls` | `id`, `conversation_id` (FK), `turn_id` (FK, indexed), `position` (unique with `conversation_id`), `tool_use_id`, `name`, `input`, `result_content`, `is_error`, `listing_ids`, `citations`, `duration_ms`, timestamps |
| `pending_actions` | `id`, `public_id` (UUID, unique), `conversation_id` (FK, indexed), `type`, `payload` (`json`: the contact details), `summary`, `status` (`pending`, `confirmed`, `declined`, `replaced`, `expired`, `failed`), `expires_at`, `resolved_at`, `lead_id` (FK to `leads`, unique, nullable); a partial unique index allows one `pending` row per conversation (ADR 0058) |

Enum columns are `varchar` with a check constraint listing the allowed values; the models cast them to backed PHP enums. Foreign keys cascade on delete. Indexes on `listings` for the list endpoint, chosen by measured plans (ADR 0070, [db-performance.md](db-performance.md)): the primary key and `dealer_id` (the foreign key); over active listings only, `(created_at, id)` and `(price_cents, id)` for the cursor orderings (ADR 0039), `(dealer_id, created_at, id)` and `(body_type, fuel_type, transmission)`; `(make, model, year)` over all listings; then the HNSW index `listings_embedding_hnsw` on `embedding` (`vector_cosine_ops`, `m` 16, `ef_construction` 64; ADR 0044) and the GIN index `listings_search_vector_gin` on `search_vector`. `search_vector` is generated from the title (weight A), make and model (B) and description (C) with the text search configuration `search.fulltext.config` (`english`, `config/search.php`). `mileage_max` and the price range have no index of their own (they filter while an ordering index is walked); the plans and the reasons are in [db-performance.md](db-performance.md). Row locks on listings and leads are taken in one order, see the Locking section of [events.md](events.md) (ADR 0071); the knobs are in `config/leads.php`.

## API

The contract is `openapi/openapi.yaml`; it changes before the code does (ADR 0021). The read API is public in the MVP (ADR 0037) and every `/api/*` response is JSON, errors included (ADR 0038). Routes are in `routes/api.php` under `/api/v1`.

| Route name | Request | Notes |
|---|---|---|
| `api.v1.listings.index` | `GET /api/v1/listings` | Active listings only. Filters `make`, `model`, `year_min`, `year_max`, `price_min`, `price_max` (cents), `mileage_max`, `body_type`, `transmission`, `fuel_type`, `dealer_id`; `sort` = `newest` (default), `price_asc`, `price_desc`; cursor pagination with `cursor` and `per_page` (default 20, 1 to 100), ADR 0039. Validated by `ListingIndexRequest` (422 with field errors). The dealer is embedded and loaded with one extra query, whatever the page size. |
| `api.v1.listings.show` | `GET /api/v1/listings/{id}` | One listing with its dealer; sold listings included; 404 as JSON for an unknown id. |
| `api.v1.listings.search` | `GET /api/v1/listings/search` | Text search: `q` (required, 1 to 200 characters), `mode` = `hybrid` (default), `fulltext` or `vector`, `limit` (default 10, 1 to 50), filters `make`, `model`, `body_type`, `transmission`, `fuel_type`, `dealer_id`, and `lang` = `en` (default), `fr` or `es` (the language of `q`: `en` searches the listings, `fr` and `es` the translations of that language; ADR 0061). Active listings, best first, each with its dealer and a `score` whose meaning depends on the mode (text rank, cosine similarity 0 to 1, or Reciprocal Rank Fusion score); the response has `meta.mode` and `meta.lang`; a hit of a French or Spanish search carries `translation` (`language`, `title`, `description`) next to the English original. No pagination. A `q` without letters or digits gives an empty list. `hybrid` is computed in PostgreSQL and answers 500 under another `VECTOR_STORE` than `pgvector`. Validated by `ListingSearchRequest`. |

| `api.v1.knowledge.search` | `GET /api/v1/knowledge/search` | Passages of dealer documents that match a question, each with its citation: `q` (required, 1 to 200 characters), `mode` = `hybrid` (default), `fulltext` or `vector`, `limit` (default 5, 1 to 20), `dealer_id`, `topic`. Best first, with a `score` per mode as for listings; `meta.mode`. No pagination. Rate limited per address like listing search, counted apart (limiter `knowledge-search`). Vector and hybrid answer 500 under another `VECTOR_STORE` than `pgvector`. Validated by `KnowledgeSearchRequest`. |
| `api.v1.chat.store` | `POST /api/v1/chat` | `message` (1 to 2000 characters), optional `conversation_id`; runs a turn of a stored conversation (ADR 0057). Returns `conversation_id`, `answer`, `listing_ids`, `citations`, `follow_up_questions`, `pending_action`, `stop_cause`. 404 for an unknown or malformed conversation id. Rate limited per address by the limiter `chat` (`agent.chat.rate_limit_per_minute`, 10), counted apart from the searches. |
| `api.v1.chat.show` | `GET /api/v1/chat/{conversation_id}` | The user messages and final answers of the conversation and its pending action; no tool payloads. |
| `api.v1.chat.actions.confirm`, `api.v1.chat.actions.decline` | `POST /api/v1/chat/{conversation_id}/actions/{action_id}/confirm` and `.../decline` | The user's decision about an action the assistant proposed (ADR 0058). `confirm` creates the lead; both are idempotent; 404, 409 (declined, replaced, failed, listing no longer active) and 410 (expired). |

Feature tests in `tests/Feature/Api` check every response against the contract (ADR 0041).

### GraphQL

`POST /graphql` (Lighthouse, ADR 0060) offers one read path next to REST: `searchListings(query, mode, lang, filter, limit)` (`lang` is `EN`, `FR` or `ES`; a hit has `language` and, for FR and ES, `translation`), the same search as `GET /api/v1/listings/search` with the same rules and scores, returning `ListingHit` objects with a nested `Dealer`, so the client chooses fields and depth. The schema is `graphql/schema.graphql`; it is not part of `openapi/openapi.yaml`. The resolver (`app/Modules/Listings/GraphQL/SearchListings.php`) validates with the rules the REST requests use (`ListingSearchRules`, `UnsafeText`), calls `ListingSearch`, and shows hits through `ListingSearchHitResource`. Limits (`config/lighthouse.php`): query depth 2, complexity 60 (a search costs 25), no batches (400) and no multipart bodies (415), introspection only in `local` and `testing`, no IDE route, and the limiter `listing-search` shared with the REST search. Every response is JSON; errors carry no trace unless `APP_DEBUG` is on.

What it deliberately does not cover: the other read endpoints (list, show, knowledge search), the chat and the confirmation of actions (commands stay on REST, the primary contract), mutations and subscriptions, authentication (the endpoint is public like the REST read API, ADR 0037).

## Synthetic data

`make seed` (`php artisan listings:seed`) replaces dealers, listings and leads with deterministic synthetic data (ADR 0042): options `--count` (default 20000), `--dealers` (200), `--seed` (1), `--chunk` (1000, at most 4000), `--force` (required outside local and testing). The dealer documents and their chunks refer to dealers, so it deletes them as well. `make seed-docs` writes the documents afterwards.

## Embeddings and vector search

`make embed ARGS="--sync"` (`php artisan listings:embed`) embeds listings in batches through the job `EmbedListings`, which skips a listing whose stored `embedding_hash` (SHA-256 over the embedder's model string and the listing text) is still current; `--all` re-embeds everything. There is no observer: embedding is a backfill (ADR 0043). `PgvectorStore::nearest` applies `hnsw.ef_search` and `hnsw.iterative_scan` from `config/vector.php` to every query, scoped to a transaction (ADR 0044); `GET /api/v1/listings/search` is rate limited per client address (limiter `listing-search`, 60 a minute by default). How it works, the measurements and how to repeat them: [vector-search.md](vector-search.md).

## Full-text and hybrid search

`ListingFullTextSearch` ranks active listings by `ts_rank` over `listings.search_vector` (the parser is `search.fulltext.parser`: `websearch` by default, `or` as an evaluation alternative), with the same equality filters and the id as the tie-break (ADR 0046). `ListingHybridSearch` runs one SQL statement that takes the top `search.hybrid.candidates` (100) of a full-text list and of a vector list, both filtered, and fuses them with Reciprocal Rank Fusion with `search.hybrid.rrf_k` (60); a query with no full-text terms or a zero embedding is answered from the other list (ADR 0045). `ListingSearch::search($mode, $query, $limit, $filters)` is the entry point for the endpoint and later for the agent tools. Quality of the three modes, measured on a golden set, and the reasoning behind the parameters: [retrieval-eval.md](retrieval-eval.md) (ADR 0047); `make retrieval-eval` repeats it.

## Translation and search in French and Spanish

Listings are English; `make translate ARGS="--language=fr --sync"` (`listings:translate`, job `TranslateListings`) translates the title and description of each into French or Spanish with the `Translator` swap point (`TRANSLATION_PROVIDER`, default `glossary`: **a deterministic mock of machine translation, not a translator**, ADR 0062), embeds the translation in the same pass and stores both in `listing_translations`, skipping what is current by hash. `ListingSearch::search($mode, $query, $limit, $filters, $language)` searches `listings` for `en` and the translation rows of the language otherwise (`ListingTranslationSearch`, through the same `PostgresRankedSearch` with the translation table as the joined source, ADR 0061). The agent defaults the language of `search_listings` and of its fallback answer with a stop-word heuristic (`LanguageDetector`, ADR 0063). Dealer documents stay English-only. Everything about it, its limits and how to run it: [multilingual.md](multilingual.md); measurements: [retrieval-eval.md](retrieval-eval.md).

## Retrieval over dealer documents

`make seed-docs` (`php artisan knowledge:seed`) replaces the dealer documents with synthetic ones for a seeded subset of the dealers (12 dealers, 54 documents; `--dealers`, `--seed`, `--force`). `make index-docs` (`knowledge:index`) cuts each document with `Chunker` (sentence boundaries, `knowledge.chunking.size` 400 and `overlap` 100 characters, ADR 0049) and embeds the chunks; it cuts a document again only when its body hash or the chunking parameters changed, replaces the chunks of a changed document in one transaction, and embeds only chunks for which no stored vector has the same text and model (ADR 0048). `Retriever::retrieve($question, $limit, $dealerId, $topic, $mode)` ranks chunks with `PostgresRankedSearch` (full-text, vector or hybrid with RRF, parser `or`, k 10, 50 candidates, `config/knowledge.php`; ADR 0052), reduces overlapping chunks of one document to the best ranked one (ADR 0050) and returns `Passage`s with a `Citation` (document, dealer, topic, chunk position, character offsets). `make rag-eval` (`knowledge:retrieval-eval`) measures it on a golden set of 44 questions and compares chunk sizes. Pipeline, tables and the limits of the numbers: [rag.md](rag.md).

## Agent

`AgentLoop::run($userMessage, $history, $allowedTools)` asks the `LlmClient` (the scoped binding, ADR 0033), runs every tool the model calls in a response, sends the results back in one message and asks again, until the model answers or a limit ends the run (`agent.limits.*` in `config/agent.php`: 8 model calls, a 30000-token budget, 60 seconds; each limit has its own `StopCause` and a fixed fallback answer, never an exception). The tools are classes behind the `Tool` contract (`search_listings`, `get_listing`, `compare_listings`, `search_docs`, thin over `ListingSearch` and `Retriever`, and `create_dealer_lead`, which only proposes a request that the user confirms with an HTTP call of their own, ADR 0058); their input is validated against a JSON Schema (`opis/json-schema`) before they run, a run may call only the tools of its allow-list, and a tool result is capped, deterministic JSON in which every text that comes from data sits inside an `<untrusted_data>` delimiter (ADR 0054). The model answers by calling the terminal tool `final_answer`; the loop checks in code that every listing id and every citation of that answer was returned by a tool in the same run and drops the rest (ADR 0055). The loop keeps no state between runs. The chat API stores each conversation (`ConversationService`, one transaction that locks the conversation row) and gives the loop a bounded history and the grounding of earlier turns (ADR 0057). `create_dealer_lead` only proposes: the proposal is a pending action, and a lead is created only by the user's confirm call (ADR 0058). There is no real model yet (`LLM_PROVIDER=fake`, or the rule-based mock, ADR 0059): the loop is tested and evaluated against scripted model turns, `make evals` (ADR 0056). Every model call goes through `ResilientLlmClient( TracingLlmClient( implementation ) )`: a failure of the provider (typed `LlmException`s) is retried with backoff and then one fallback model is tried (ADR 0065), every attempt is a row of `llm_calls` with cost in integer micro-units and no prompt text (ADR 0064), and a conversation has a cost ceiling (ADR 0066); `/api/*` and `/graphql` carry an `X-Request-Id` into the logs and the rows. [observability.md](observability.md). Details, limits and what the evals do not show: [agent.md](agent.md). Where the system deliberately does not use a model (filtering, keyword matching, change detection, grounding, permissions, arithmetic, language routing, retries) and what is still a stand-in: [ADR 0072](adr/0072-an-llm-is-used-only-where-deterministic-code-cannot-do-the-task.md).

## Domain events

A confirmed lead is announced as `lead.created` through a transactional outbox: `PendingActionService::confirm` writes the event to `outbox_events` in the transaction that creates the lead, `outbox:relay` publishes it through the `EventBus` contract at least once (`FOR UPDATE SKIP LOCKED`, exponential backoff), and `leads:notify-dealer` consumes it from RabbitMQ with a retry queue and a dead-letter queue, idempotently by event id (`processed_events`), and mails the dealer. With `EVENT_BUS_DRIVER=log` the relay logs the event and there is no consumer. The mail goes to the log (`MAIL_MAILER=log`): nothing is really sent. The flow, the guarantees at each hop and the failures are in [events.md](events.md); ADR 0068 and 0069; replaying the dead-letter queue: [runbooks/replay-dlq.md](runbooks/replay-dlq.md).

## Swap points

ADR 0022 lists them; one environment variable selects each implementation, code does not change. The defaults need no optional service and no secret. Where Laravel has a driver system it is used as is; elsewhere `App\Shared\SharedServiceProvider` binds the implementation chosen by config (ADR 0032, 0033). Options without an implementation are stubs that throw `App\Shared\DriverNotImplemented`.

| Concern | Variable | Default | Other options | Code |
|---|---|---|---|---|
| Queue | `QUEUE_CONNECTION` | `database` | `redis` (Horizon, profile `redis`) | Laravel |
| Cache, sessions | `CACHE_STORE`, `SESSION_DRIVER` | `database` | `redis` (profile `redis`) | Laravel |
| Full-text search | `SCOUT_DRIVER` | `database` | `elasticsearch` (stub engine) | Laravel Scout, `App\Shared\Search` |
| Vector store | `VECTOR_STORE` | `pgvector` | `elasticsearch`, `qdrant` (stubs) | `App\Shared\VectorStore\VectorStore`, `config/vector.php` |
| Embeddings | `EMBEDDING_PROVIDER`, `EMBEDDING_DIMENSIONS` | `fake`, 256 | `openai` (stub) | `App\Shared\Embedding\Embedder`, `config/embedding.php` |
| LLM | `LLM_PROVIDER` | `fake` | `rule_based` (a mock for demonstrations, ADR 0059), `anthropic`, `openai` (stubs) | `App\Shared\Llm\LlmClient`, `config/llm.php` |
| Translation | `TRANSLATION_PROVIDER` | `glossary` (a mock, ADR 0062) | `llm` (stub) | `App\Shared\Translation\Translator`, `config/translation.php` |
| Domain events | `EVENT_BUS_DRIVER` | `log` | `rabbitmq` (profile `rabbitmq`) | `App\Shared\Events\EventBus`, `config/eventbus.php` |
| Log format | `LOG_FORMAT` | `json` in `staging` and `production`, `line` elsewhere (ADR 0073) | `json`, `line` | Laravel's logging, `App\Shared\Logging\StructuredLogFormatter`, `config/logging.php` |

Hybrid search is the exception to the vector store swap point: it reads the pgvector column in its own SQL and refuses to run under another `VECTOR_STORE` (ADR 0045; the vector and hybrid retrieval over document chunks too, ADR 0051); full-text search over listings is PostgreSQL, not Scout (ADR 0046).

A driver is switched by setting its variable in the committed `envs/<env>.env` (non-secret configuration, ADR 0010); the secrets file holds only secrets.

Optional services run as compose profiles defined in `compose.local.yaml` (ADR 0034) and enabled through `COMPOSE_PROFILES`: `redis` (Redis and Horizon), `scheduler` (the scheduled commands) and `rabbitmq` (the broker and the lead consumer). Plain `make up` starts none of them. Staging and production define none.

Keys the stack would otherwise miss (the RabbitMQ user and password, provider API keys) come from the committed `envs/mock.env` for `local` and `test`; real values in the local secrets file override them (ADR 0031).

The fake LLM client holds a scripted queue and the requests it received, so it is bound per request, not as a singleton: nothing leaks between requests of an Octane worker. The same goes for the trace context (`LlmTraceContext`: request id, conversation, attempt, run deadline). The `LlmClient` binding is wrapped in the tracing and the retrying decorators whichever provider is selected, so the fake and the stand-in are traced like a real client.

## Configuration

No `.env` in the application root (ADR 0004). The same files feed compose and the container:

```
envs/<env>.env ──┐
                 ├──▶ make ──▶ docker compose --env-file   → ${VAR} in compose files (e.g. POSTGRES_* from DB_*)
envs/secrets/    │
<env>.env        └──▶ compose.<env>.yaml env_file          → app container environment
(optional; staging and production get secrets from the platform, ADR 0013)
                                                             │
                                                             ▼
                                         php-fpm workers (clear_env = no) or Octane → Laravel env()
```

Details: [envs/README.md](../envs/README.md).

## Trusted proxies

nginx is the only peer of `app` (the app ports are not published). `bootstrap/app.php` trusts `X-Forwarded-*` only from private address ranges (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`), where every compose network lives: the exact subnet of a compose network is assigned at start, so a single address cannot be configured, and `*` would also trust a client that reached the app directly. A peer outside those ranges has its forwarded headers ignored. Because private peers are trusted, nginx is the edge and overwrites the headers instead of appending to a client-supplied chain: `X-Forwarded-For` is `$remote_addr` and `X-Forwarded-Proto` is `$scheme`, as proxy headers for `frankenphp` and as FastCGI parameters for `fpm`. Without that, a client coming through the Docker gateway (a private address) could set its own address. Behind a load balancer the trusted list and these two lines are the place to change.

## Data flow

1. A request reaches nginx on port 8080.
2. nginx passes it to `app`: under `fpm` over FastCGI to php-fpm, always with `public/index.php` as the script; under `frankenphp` as an HTTP request to Octane on port 8000, with the upstream `Server` header hidden.
3. Laravel handles it and reads or writes PostgreSQL. Under Octane the application stays booted between requests, so code must not keep per-request state in singletons or static properties (ADR 0022).

Decisions behind this design are recorded in the [ADR index](adr/README.md).
