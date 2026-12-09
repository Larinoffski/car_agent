# Architecture decision records

One decision per record (ADR 0008); copy [template.md](template.md) for a new one. Status values: Proposed, Accepted, Superseded by NNNN, Deprecated. The status column is read from each file. ADR 0017 stays Accepted but is narrowed by ADR 0046 (ranked full-text search over listings is PostgreSQL, not Scout).

| No. | Title | Status |
|---|---|---|
| [0001](0001-record-architecture-decisions.md) | Record architecture decisions | Accepted |
| [0002](0002-environments-and-secrets.md) | Environments and secrets layout | Superseded by 0009, 0010, 0011, 0012, 0013 |
| [0003](0003-agents-do-not-edit-environment-files.md) | Agents do not edit environment files | Superseded by 0014 |
| [0004](0004-application-stack.md) | Application stack | Superseded by 0015, 0016, 0017, 0018, 0019, 0020, 0021 |
| [0005](0005-switchable-drivers.md) | Switchable drivers | Superseded by 0022 |
| [0006](0006-one-compose-project-for-all-environments.md) | One compose project for all environments | Superseded by 0023, 0024 |
| [0007](0007-ci-runs-the-test-environment.md) | CI runs the test environment | Accepted |
| [0008](0008-one-adr-records-one-decision.md) | One ADR records one decision | Accepted |
| [0009](0009-compose-base-and-overlay-per-environment.md) | Compose base file and one overlay per environment | Accepted |
| [0010](0010-non-secret-configuration-in-committed-env-files.md) | Non-secret configuration in committed env files | Accepted |
| [0011](0011-local-secrets-inside-the-repository.md) | Local secrets inside the repository | Accepted |
| [0012](0012-test-and-ci-run-without-secrets.md) | Test and CI run without secrets | Accepted |
| [0013](0013-deployed-secrets-from-the-platform-store.md) | Staging and production secrets injected at deploy time | Accepted |
| [0014](0014-agents-do-not-edit-environment-files.md) | Agents do not edit environment files | Superseded by 0028 |
| [0015](0015-laravel-12-on-php-8-4.md) | Laravel 12 on PHP 8.4 | Accepted |
| [0016](0016-postgresql-18-with-pgvector.md) | PostgreSQL 18 with pgvector | Accepted |
| [0017](0017-full-text-search-scout-elasticsearch.md) | Full-text search through Laravel Scout and Elasticsearch | Accepted |
| [0018](0018-one-dockerfile-two-bases.md) | One Dockerfile, two PHP bases, dev and prod targets | Accepted |
| [0019](0019-nginx-in-front-of-every-runtime.md) | nginx in front of every runtime | Accepted |
| [0020](0020-configuration-through-environment-variables.md) | Configuration through environment variables | Accepted |
| [0021](0021-api-first-no-frontend-build.md) | API-first, no frontend build | Accepted |
| [0022](0022-switchable-drivers.md) | Switchable drivers | Accepted |
| [0023](0023-one-compose-project-until-first-deployment.md) | One compose project until the first real deployment | Accepted |
| [0024](0024-tests-use-a-second-database.md) | Tests use a second database in the same PostgreSQL | Accepted |
| [0025](0025-all-environment-variables-are-required.md) | All environment variables are required | Accepted |
| [0026](0026-ci-secrets-from-github-environments.md) | CI secrets come from GitHub Environments | Accepted |
| [0027](0027-main-builds-the-staging-image.md) | main builds the staging image | Accepted |
| [0028](0028-agents-read-committed-env-files.md) | Agents read committed env files | Accepted |
| [0029](0029-zts-base-from-the-official-frankenphp-image.md) | ZTS base from the official FrankenPHP image | Accepted |
| [0030](0030-development-reload-with-max-requests.md) | Development reload with `--max-requests=1` | Accepted |
| [0031](0031-mocked-keys-in-a-committed-file.md) | Mocked keys in a committed file | Accepted |
| [0032](0032-swap-point-contracts-are-provider-neutral.md) | Swap-point contracts are provider-neutral | Accepted |
| [0033](0033-stateful-fakes-are-bound-per-request.md) | Stateful fakes are bound per request | Accepted |
| [0034](0034-optional-services-in-the-local-overlay.md) | Optional services live in the local overlay behind profiles | Accepted |
| [0035](0035-dev-containers-run-as-the-host-user.md) | Development containers run as the host user | Accepted |
| [0036](0036-domain-modules-under-app-modules.md) | Domain code lives in modules under app/Modules | Accepted |
| [0037](0037-public-read-api-in-the-mvp.md) | The read API is public in the MVP | Accepted |
| [0038](0038-api-errors-are-always-json.md) | Every /api response is JSON, errors included | Accepted |
| [0039](0039-cursor-pagination-with-id-tie-break.md) | Lists use cursor pagination with the id as the last sort key | Accepted |
| [0040](0040-money-is-stored-as-integer-cents.md) | Money is stored and exchanged as integer cents | Accepted |
| [0041](0041-api-responses-are-validated-against-the-contract.md) | Feature tests validate responses against openapi.yaml | Accepted |
| [0042](0042-deterministic-synthetic-listings.md) | Demo data is synthetic, deterministic and loaded by one command | Accepted |
| [0043](0043-embeddings-live-on-the-row-with-model-and-hash.md) | Embeddings live on the listing row with model and content hash, refreshed by a backfill command | Accepted |
| [0044](0044-hnsw-parameters-and-query-time-settings.md) | HNSW parameters and query-time settings are chosen from measurements | Accepted |
| [0045](0045-hybrid-search-is-computed-in-postgresql-with-rrf.md) | Hybrid search is computed in PostgreSQL, in one statement, with Reciprocal Rank Fusion | Accepted |
| [0046](0046-ranked-full-text-uses-a-tsvector-column-not-scout.md) | Ranked full-text search for listings uses a tsvector column directly, not Laravel Scout | Accepted |
| [0047](0047-retrieval-quality-is-measured-with-a-rule-based-golden-set.md) | Retrieval quality is measured with a rule-based golden set, and the search parameters cite the numbers | Accepted |
| [0048](0048-chunks-are-rows-with-citation-offsets.md) | Document chunks are rows of their own table with character offsets, and a document records how its chunks were cut | Accepted |
| [0049](0049-chunks-are-cut-at-sentence-boundaries-400-100.md) | Documents are cut at sentence boundaries into chunks of 400 characters with an overlap of 100 | Accepted |
| [0050](0050-overlapping-chunks-keep-the-best-ranked.md) | Of two overlapping chunks of one document in a result only the better ranked is kept | Accepted |
| [0051](0051-shared-search-and-embedding-code-moves-to-app-shared.md) | The embedding hash, batch embedding step, ranked PostgreSQL search, tsquery builder and metrics move to app/Shared | Accepted |
| [0052](0052-retrieval-over-chunks-is-tuned-on-its-own-golden-set.md) | Retrieval over chunks is measured on a golden set of its own, and its parser and RRF constant cite the numbers | Accepted |
| [0053](0053-own-agent-loop-on-the-llmclient-contract.md) | The agent loop is our own code on the LlmClient contract, without an agent framework | Accepted |
| [0054](0054-tools-are-classes-with-schema-validated-input-and-a-per-run-allow-list.md) | Tools are classes with JSON-Schema-validated input and a per-run allow-list | Accepted |
| [0055](0055-the-structured-answer-is-a-terminal-tool-and-is-grounded-in-code.md) | The structured answer is a terminal tool, and grounding is checked in code | Accepted |
| [0056](0056-evals-run-on-recorded-model-turns-as-a-separate-group.md) | Evals run on recorded model turns, as a separate group | Accepted |
| [0057](0057-conversations-are-stored-as-turns-with-the-transcript-and-a-uuid-credential.md) | Conversations are stored as turns with the transcript, and the UUID is the only credential | Accepted |
| [0058](0058-a-tool-with-a-side-effect-proposes-and-a-user-request-confirms.md) | A tool with a side effect proposes, and a request made by the user confirms | Accepted |
| [0059](0059-a-rule-based-stand-in-model-for-local-demonstrations.md) | A rule-based stand-in model for local demonstrations | Accepted |
| [0060](0060-graphql-is-offered-next-to-rest-for-reading-listings.md) | GraphQL is offered next to REST for reading listings | Accepted |
| [0061](0061-translate-at-write-time-and-search-in-the-language-of-the-query.md) | Listing text is translated at write time and searched in the language of the query | Accepted |
| [0062](0062-the-translator-is-a-swap-point-with-a-glossary-stand-in.md) | The Translator is a swap point; the default is a glossary stand-in for machine translation | Accepted |
| [0063](0063-the-agent-detects-the-language-with-a-stop-word-heuristic.md) | The agent detects English, French or Spanish with a stop-word heuristic | Accepted |
| [0064](0064-llm-calls-are-traced-per-attempt-without-prompt-or-completion-text.md) | LLM calls are traced per attempt in `llm_calls`, without prompt or completion text | Accepted |
| [0065](0065-retries-with-backoff-then-one-fallback-model.md) | Retries with backoff, then one fallback model, on typed provider failures | Accepted |
| [0066](0066-cost-ceiling-per-conversation-in-integer-micro-units.md) | A cost ceiling per conversation, in integer micro-units, with placeholder prices | Accepted |
| [0067](0067-llm-as-judge-is-plumbing-until-a-real-provider-exists.md) | LLM-as-judge is plumbing until a real provider exists | Accepted |
| [0068](0068-lead-events-go-through-a-transactional-outbox.md) | A lead event is written to a transactional outbox and relayed at least once | Accepted |
| [0069](0069-the-dealer-is-notified-by-an-idempotent-consumer-with-a-retry-queue-and-a-dead-letter-queue.md) | The dealer is notified by an idempotent consumer on RabbitMQ with a retry queue and a dead-letter queue | Accepted |
| [0070](0070-the-list-endpoint-indexes-are-chosen-by-measured-before-and-after-plans.md) | The indexes of the list endpoint are chosen by measured before and after plans | Accepted |
| [0071](0071-rows-are-locked-in-one-global-order-and-multi-row-writers-fail-fast.md) | Rows are locked in one global order, and multi-row writers fail fast on a lock wait | Accepted |
| [0072](0072-an-llm-is-used-only-where-deterministic-code-cannot-do-the-task.md) | An LLM is used only where deterministic code cannot do the task | Accepted |
| [0073](0073-logs-are-json-lines-with-correlation-ids-in-deployed-environments.md) | Logs are JSON lines with correlation ids in deployed environments | Accepted |
| [0074](0074-deployment-target-and-shape.md) | Deployment target and shape | Proposed |
