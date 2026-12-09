# car_agent

The back end of a car-listings assistant. A public API searches car listings (filters, full-text, vector and hybrid search, in English, French and Spanish) and dealer documents (with citations); a chat agent answers questions by calling those searches as tools, and can propose a request to a dealer that becomes a lead only when the user confirms it with a call of their own. A confirmed lead goes through a transactional outbox and a message broker to an idempotent consumer that notifies the dealer. Laravel 12 on PHP 8.4 (php-fpm or FrankenPHP through Octane, behind nginx), PostgreSQL 18 with pgvector; everything runs in Docker. **There is no real model, embedder, translator or mail transport yet**: see [what is real and what is a stand-in](#what-is-real-and-what-is-a-stand-in).

## Architecture

```mermaid
flowchart LR
    client([clients: curl, browser]) --> nginx["nginx :8080"]
    nginx -->|"FastCGI (fpm) or HTTP (FrankenPHP)"| app["app: Laravel 12<br/>php-fpm or Octane"]

    subgraph modules["app/Modules"]
        listings["Listings<br/>filters, search, translations"]
        knowledge["Knowledge<br/>chunks, citations"]
        agent["Agent<br/>loop, tools, conversations"]
        leads["Leads<br/>proposal, confirmation, locks"]
    end
    app --> modules
    modules --> pg[("PostgreSQL 18 + pgvector<br/>data, vectors, full-text, outbox, llm_calls")]

    agent -->|"tool calls"| listings
    agent -->|"tool calls"| knowledge
    agent -->|"create_dealer_lead: proposes only"| leads
    agent -.->|"LlmClient: fake or rule-based"| model["model (stand-in)"]

    leads -->|"confirm: lead + outbox row, one transaction"| pg
    pg -->|"outbox:relay"| broker{{"RabbitMQ"}}
    broker -->|"lead.created"| consumer["leads:notify-dealer"]
    consumer -->|"mail (log)"| dealer([dealer])
    consumer --> pg
```

The agent loop: the model picks a tool and its arguments; the loop validates them against the tool's JSON Schema, runs the tools the run allows, feeds the results back, and ends on a structured `final_answer` whose listing ids and citations are checked in code against the tool results of that run. `create_dealer_lead` only proposes. The outbox path: the confirmation writes the lead and its `lead.created` event in one transaction; `outbox:relay` publishes it at least once; the consumer records the event id and mails the dealer once. More: [docs/architecture.md](docs/architecture.md), [docs/agent.md](docs/agent.md), [docs/events.md](docs/events.md).

## Quick start

From a fresh clone to a first search and a first chat. Prerequisites: Docker with Compose 2.24 or newer, `make`, `curl` and `openssl` on the host. Always go through `make`: `docker compose` called directly lacks the variables the Makefile exports.

**1. Create the secrets file by hand.** Nothing that reaches the repository holds a secret, so the first two values are yours to make:

```sh
cp envs/secrets.env.example envs/secrets/local.env
echo "APP_KEY=base64:$(openssl rand -base64 32)" >> envs/secrets/local.env
echo "DB_PASSWORD=$(openssl rand -hex 16)" >> envs/secrets/local.env
```

`APP_KEY` and `DB_PASSWORD` are the only required keys; the provider keys in the template stay commented out (the mocks of `envs/mock.env` stand in). Compose refuses to run any command until both are defined (ADR 0025).

**2. Select the rule-based stand-in model by hand.** The driver switches are non-secret configuration and belong in the committed `envs/local.env` (ADR 0010), which you edit yourself: add the line `LLM_PROVIDER=rule_based`. Without it the chat answers with a fixed text (`LLM_PROVIDER=fake`).

**3. Build, start, create the data.**

```sh
make build
make composer CMD=install
make up
make artisan CMD="migrate"
make seed                      # 20000 listings and 200 dealers, the same every time
make embed ARGS="--sync"       # vectors of the listings (the hashing embedder)
make seed-docs                 # 54 dealer documents for 12 dealers
make index-docs                # chunk and embed them
make smoke                     # GET /up through nginx: 200
```

`make up` after step 2 recreates the container with the new variable. `make seed` and `make seed-docs` replace data: do not run them on a database you want to keep.

**4. A first search.**

```sh
curl 'http://127.0.0.1:8080/api/v1/listings/search?q=family+suv+all-wheel+drive&make=Toyota&limit=3'
```

**5. A first chat** (needs step 2; the walk-through that creates a lead is in [Trying the chat without a model](#trying-the-chat-without-a-model)).

```sh
curl -s http://127.0.0.1:8080/api/v1/chat -H 'Content-Type: application/json' -d '{"message":"family SUV with all-wheel drive"}'
```

The answer lists the matching listings the tools returned, with the `conversation_id` to continue with. Swagger UI renders the contract at http://127.0.0.1:8081.

## What is real and what is a stand-in

| Part | What runs | Real or stand-in | Switch |
|---|---|---|---|
| Language model | `fake` (scripted turns, a fixed answer) or `rule_based` (keywords pick the tools; understands no language) | **Stand-in.** `anthropic` and `openai` are stubs that throw `DriverNotImplemented` | `LLM_PROVIDER` |
| Embeddings | `fake`: feature hashing of the words into 256 dimensions; its closeness is lexical | **Stand-in.** `openai` is a stub | `EMBEDDING_PROVIDER` |
| Translation (French, Spanish) | `glossary`: a phrase-and-word table, not fluent | **Stand-in.** `llm` is a stub | `TRANSLATION_PROVIDER` |
| Mail to the dealer | written to the log | **Stand-in** | `MAIL_MAILER` (`log`; `smtp` needs a server) |
| Answer judge | plumbing: runs, is traced, scores nothing real | **Stand-in** ([ADR 0067](docs/adr/0067-llm-as-judge-is-plumbing-until-a-real-provider-exists.md)) | |
| Domain events | `log` bus (logs the event, no consumer) by default; RabbitMQ through the `rabbitmq` profile | **Real** broker and consumer, off by default | `EVENT_BUS_DRIVER` |
| PostgreSQL, pgvector, HNSW, full-text, RRF hybrid search, outbox, locks, the agent loop and its validation, the trace and the cost ceiling | as described | **Real**; the data is synthetic | |
| Metrics of quality | recall, MRR, nDCG on synthetic data and a rule-based golden set | They compare configurations; they say nothing about semantic quality or real users ([docs/retrieval-eval.md](docs/retrieval-eval.md)) | |

Prices in `config/llm.php` are placeholders: no price list was consulted.

## Trade-offs

Each is a recorded decision; the full list is the [ADR index](docs/adr/README.md).

- Postgres does everything it can (vectors, full-text, hybrid fusion, outbox) instead of an extra search engine: one store to run and to back up, at the price of search that scales with the database ([ADR 0016](docs/adr/0016-postgresql-18-with-pgvector.md), [0045](docs/adr/0045-hybrid-search-is-computed-in-postgresql-with-rrf.md), [0046](docs/adr/0046-ranked-full-text-uses-a-tsvector-column-not-scout.md)).
- Embeddings live on the row with the model and a hash, and nothing observes writes: a backfill command refreshes what is stale ([ADR 0043](docs/adr/0043-embeddings-live-on-the-row-with-model-and-hash.md)).
- An own agent loop on a provider-neutral `LlmClient`, not a framework ([ADR 0053](docs/adr/0053-own-agent-loop-on-the-llmclient-contract.md), [0032](docs/adr/0032-swap-point-contracts-are-provider-neutral.md)).
- A model never creates a lead: a tool proposes, the user's own call confirms ([ADR 0058](docs/adr/0058-a-tool-with-a-side-effect-proposes-and-a-user-request-confirms.md)); and an LLM is used only where code cannot do the task ([ADR 0072](docs/adr/0072-an-llm-is-used-only-where-deterministic-code-cannot-do-the-task.md)).
- A conversation has no account: its UUID is its only credential, and the public API has no authentication in the MVP ([ADR 0057](docs/adr/0057-conversations-are-stored-as-turns-with-the-transcript-and-a-uuid-credential.md), [0037](docs/adr/0037-public-read-api-in-the-mvp.md)).
- Events go through a transactional outbox, delivered at least once and consumed idempotently, with a retry queue and a dead-letter queue ([ADR 0068](docs/adr/0068-lead-events-go-through-a-transactional-outbox.md), [0069](docs/adr/0069-the-dealer-is-notified-by-an-idempotent-consumer-with-a-retry-queue-and-a-dead-letter-queue.md)).
- Model calls are traced per attempt without prompt or completion text; retries, then one fallback model, under a cost ceiling per conversation ([ADR 0064](docs/adr/0064-llm-calls-are-traced-per-attempt-without-prompt-or-completion-text.md), [0065](docs/adr/0065-retries-with-backoff-then-one-fallback-model.md), [0066](docs/adr/0066-cost-ceiling-per-conversation-in-integer-micro-units.md)).
- Translation at write time, with a mock translator behind a swap point ([ADR 0061](docs/adr/0061-translate-at-write-time-and-search-in-the-language-of-the-query.md), [0062](docs/adr/0062-the-translator-is-a-swap-point-with-a-glossary-stand-in.md)).
- Two web runtimes, one Dockerfile, nginx in front of both ([ADR 0018](docs/adr/0018-one-dockerfile-two-bases.md), [0019](docs/adr/0019-nginx-in-front-of-every-runtime.md)); every driver is one environment variable ([ADR 0022](docs/adr/0022-switchable-drivers.md)); optional services are compose profiles that plain `make up` does not start ([ADR 0034](docs/adr/0034-optional-services-in-the-local-overlay.md)).
- Logs are JSON lines in deployed environments, readable lines locally ([ADR 0073](docs/adr/0073-logs-are-json-lines-with-correlation-ids-in-deployed-environments.md)).
- A deployment target is proposed, not built ([ADR 0074](docs/adr/0074-deployment-target-and-shape.md), [docs/deployment-aws.md](docs/deployment-aws.md)).

## Running the stack

The [quick start](#quick-start) is the short path. The pieces, in the order they are needed: the secrets file (`envs/secrets.env.example` copied to `envs/secrets/local.env`), `make build`, `make composer CMD=install`, `make up`.

By default the app runs on php-fpm. To run it on FrankenPHP through Laravel Octane, pass `APP_RUNTIME` to the commands that build and start the stack; no env file needs editing:

```sh
make build APP_RUNTIME=frankenphp
make up APP_RUNTIME=frankenphp
curl -i http://127.0.0.1:8080/up
```

In both cases nginx is the entry point on port 8080. Under FrankenPHP the development target restarts the Octane worker after every request, so the first request after a code edit may still run the previous code (ADR 0030). Both runtimes share the image name `car_agent-app`, so switching back to php-fpm takes `make build` and `make up` without the variable.

Both runtimes behind nginx are checked by `make smoke`: it requests `GET /up` through nginx from inside the compose network, so it also works with `ENV=test`, where no host port is published, and fails unless the answer is 200. The stack must be up. CI runs it for `fpm` and `frankenphp`.

In the dev containers the application and every `make` command run with the uid and gid of the host user who owns the checkout (the Makefile exports `HOST_UID` and `HOST_GID`, ADR 0035). On Linux that keeps `storage/`, `bootstrap/cache` and the files written by `make composer` owned by you. Always go through `make`: `docker compose` called directly lacks those variables.

### Optional services and switchable drivers

The first `make up` starts only the application, nginx, PostgreSQL and Swagger UI. Redis, Horizon, the scheduler, RabbitMQ and the lead consumer are compose profiles, enabled through `COMPOSE_PROFILES`; a driver is switched by one environment variable (the full table is in [docs/architecture.md](docs/architecture.md), ADR 0022).

```sh
make up COMPOSE_PROFILES=redis,rabbitmq      # start the optional services too
make up COMPOSE_PROFILES=rabbitmq            # or only one profile; this one starts rabbitmq and the consumer
make up COMPOSE_PROFILES=scheduler           # the scheduled commands: the outbox relay every minute, the purges daily
```

The profile `redis` starts `redis` and `horizon`; `scheduler` starts `scheduler` (`php artisan schedule:work`; without it nothing runs the commands of `routes/console.php`); `rabbitmq` starts `rabbitmq` and `consumer` (`php artisan leads:notify-dealer` with `EVENT_BUS_DRIVER=rabbitmq` in its own environment and `restart: unless-stopped`: the consumer exits when the connection is lost). A profile only starts the services. To use one, select the driver, for example `EVENT_BUS_DRIVER=rabbitmq` (domain events through RabbitMQ), `QUEUE_CONNECTION=redis` (jobs through Redis, processed by the `horizon` service) or `CACHE_STORE=redis`. Driver variables are non-secret configuration, so they belong in the committed `envs/<env>.env` of the environment (ADR 0010): edit the file yourself, for example set `EVENT_BUS_DRIVER=rabbitmq` in `envs/local.env`, then `make up`. The secrets file `envs/secrets/<env>.env` is only for the keys listed in `envs/secrets.env.example`. `LLM_PROVIDER`, `EMBEDDING_PROVIDER` and `VECTOR_STORE` default to `fake`, `fake` and `pgvector`; the other options are stubs that throw `DriverNotImplemented` naming the driver. RabbitMQ management UI: http://127.0.0.1:15673 (user and password from `envs/mock.env`, or from your secrets file).

## Listings API

The stack serves a public, read-only API over car listings. The contract is `openapi/openapi.yaml`; with `make up` Swagger UI renders it at http://localhost:8081.

```sh
make artisan CMD="migrate"
make seed                                   # 20000 listings and 200 dealers, the same every time
make seed ARGS="--count=1000 --dealers=20 --seed=2"
```

`make seed` deletes all leads, listings and dealers and replaces them; the same `--seed` gives the same data. Outside the `local` and `testing` environments it refuses to run without `--force`.

```sh
curl 'http://127.0.0.1:8080/api/v1/listings?make=Toyota&year_min=2020&sort=price_asc&per_page=5'
curl 'http://127.0.0.1:8080/api/v1/listings?cursor=<meta.next_cursor from the previous response>'   # or follow links.next
curl http://127.0.0.1:8080/api/v1/listings/1
```

Filters: `make`, `model`, `year_min`, `year_max`, `price_min`, `price_max` (in cents), `mileage_max` (km), `body_type`, `transmission`, `fuel_type`, `dealer_id`. Sorts: `newest` (default), `price_asc`, `price_desc`. Errors are JSON: 422 with field errors for bad input, 404 for an unknown id. Details: [docs/architecture.md](docs/architecture.md).

### Embeddings and vector search

Listings are embedded by a backfill command (the fake, lexical embedder by default); the search endpoint embeds the query and returns the closest active listings with a `score`.

```sh
make embed ARGS="--sync"                    # embed listings whose embedding is missing or stale; add --all to redo everything
make embed                                  # or queue the batches (needs a worker: make artisan CMD="queue:work --stop-when-empty")
curl 'http://127.0.0.1:8080/api/v1/listings/search?mode=vector&q=family+hybrid+all-wheel+drive&make=Toyota&body_type=suv&limit=5'
make artisan CMD="listings:vector-benchmark --queries=100"   # HNSW recall, latency and index build cost
```

`q` is required (1 to 200 characters), `limit` defaults to 10 (at most 50); the filters are `make`, `model`, `body_type`, `transmission`, `fuel_type` and `dealer_id`. How it works and the measured numbers: [docs/vector-search.md](docs/vector-search.md).

### Full-text, vector and hybrid search

`mode` chooses how the query is matched; the default is `hybrid`. The response carries `meta.mode`, and `score` means something different per mode (text rank, cosine similarity, Reciprocal Rank Fusion score), so compare scores within one response only.

```sh
curl 'http://127.0.0.1:8080/api/v1/listings/search?mode=fulltext&q=heated+seats+suv'   # PostgreSQL full-text, ranked by ts_rank
curl 'http://127.0.0.1:8080/api/v1/listings/search?mode=vector&q=roomy+family+hybrid'  # nearest embeddings by cosine similarity
curl 'http://127.0.0.1:8080/api/v1/listings/search?q=heated+seats+suv&make=Toyota'     # hybrid: both lists fused with RRF, filters apply to both
make retrieval-eval                                                                    # recall@10, MRR@10, nDCG@10 of the three modes on a golden set
```

`hybrid` is computed in PostgreSQL and needs `VECTOR_STORE=pgvector`: under another vector store the default mode answers 500 (JSON, with a message naming the store) instead of degrading, so such a deployment must ask for `mode=fulltext` or `mode=vector` explicitly. The embedder is the fake, lexical one, so the metrics compare configurations on synthetic data and say nothing about semantic quality: read the tables and their limits in [docs/retrieval-eval.md](docs/retrieval-eval.md).

### English, French and Spanish

Listings are written in English and can be searched in French and Spanish: `make translate ARGS="--language=fr --sync"` (and `--language=es`) translates the title and description of every listing at write time, embeds the translations and stores them in `listing_translations`; `lang=fr` or `lang=es` on the search searches them, `lang=en` (default) the listings as before. The response says which language was searched (`meta.lang`) and a hit carries the translation next to the English original. **The translator is a glossary mock, not machine translation: its French and Spanish are not fluent** (ADR 0062); it is there so that the pipeline can run and be measured offline. The French and Spanish golden queries were written from the glossary's own phrases, which favours the measured recall (docs/retrieval-eval.md). A listing without a translation is not found by a French or Spanish search, and dealer documents stay English-only.

```sh
make artisan CMD="migrate"
make translate ARGS="--language=fr --sync"       # 20000 listings in about 40 s; a second run changes nothing
make translate ARGS="--language=es --sync"
curl -G 'http://127.0.0.1:8080/api/v1/listings/search' --data-urlencode 'q=SUV avec sièges chauffants et une caméra de recul' --data-urlencode 'lang=fr' --data-urlencode 'limit=3'
make retrieval-eval ARGS="--lang=all"             # English, French and Spanish, with the cross-language baseline
```

The agent searches in the language of the user and writes its fallback answer in English, French or Spanish, chosen by a small stop-word heuristic. How it works, the limits and the numbers: [docs/multilingual.md](docs/multilingual.md), [docs/retrieval-eval.md](docs/retrieval-eval.md).

### GraphQL

The same search is offered over GraphQL at `POST /graphql` (ADR 0060), so a client chooses the fields and the depth. The schema is `graphql/schema.graphql`; it is not part of the OpenAPI contract. The rules, the scores and the rate limit are those of `GET /api/v1/listings/search`.

```sh
curl -s -X POST http://127.0.0.1:8080/graphql -H 'Content-Type: application/json' -d '{
  "query": "query($f: ListingFilter) { searchListings(query: \"heated seats suv\", mode: HYBRID, filter: $f, limit: 3) { id score title bodyType dealer { name city province } } }",
  "variables": {"f": {"make": "Toyota"}}
}'
```

Errors come back as an `errors` list with HTTP 200 (`extensions.validation` names the invalid arguments); a batch, a query deeper than 2 levels or more complex than 60 is refused. Introspection (`{ __schema { queryType { name } } }`) works in the `local` and `testing` environments only. Only the listing search is offered; the chat and its confirmations stay on REST.

## Dealer documents and retrieval (RAG)

Dealer documents (warranty, trade-in, financing, service, returns) are cut into chunks, embedded and searched; the endpoint answers a question with passages and the citation of each (document, dealer, topic, chunk, character offsets). It is the retrieval half of RAG; a later stage generates the answer.

```sh
make seed                                   # the dealers (once; the documents belong to dealers)
make seed-docs                              # 54 documents for 12 dealers, the same every time (--dealers, --seed, --force)
make index-docs                             # chunk and embed; a second run changes nothing, an edited document is cut again alone
curl 'http://127.0.0.1:8080/api/v1/knowledge/search?q=What+is+the+deductible+for+each+approved+repair+visit%3F&dealer_id=5&topic=warranty&limit=3'
make rag-eval                               # recall@5, MRR@5, nDCG@5 and document hit per mode and question class, with the chance baseline
make rag-eval ARGS="--sweep=200:0,400:100,800:100"   # compare chunk sizes and overlaps
```

`q` is required (1 to 200 characters), `limit` defaults to 5 (at most 20), `topic` is `warranty`, `trade_in`, `financing`, `service` or `returns`, and `mode` is `hybrid` (default), `fulltext` or `vector`. Vector and hybrid need `VECTOR_STORE=pgvector` (500 otherwise; `mode=fulltext` works). `make seed` deletes the documents together with the dealers. The embedder is the fake, lexical one and the corpus is tiny and synthetic: how it works, the tables behind the chunk size, and what the numbers do not show are in [docs/rag.md](docs/rag.md).

## Agent

An agent loop answers a question by calling tools: `search_listings`, `get_listing`, `compare_listings`, `search_docs` and `create_dealer_lead`. The model decides which; the loop validates every call against the tool's JSON Schema, allows only the tools of the run, runs them, and ends on the model's structured `final_answer` (listing ids, citations, follow-up questions) after checking in code that every id and citation came from a tool result of that run. Limits (8 model calls, a token budget, a timeout) end a run with a stop cause and a fallback answer. Conversations are stored in PostgreSQL and continued by their id (`POST /api/v1/chat`). `create_dealer_lead` only proposes a request to a dealer: a lead is created only when the user confirms it with a call of their own, never because the model or a chat message says so. There is **no real model**: `LLM_PROVIDER=fake` (scripted turns, the default) or `rule_based`, a mock that picks tools by keywords and understands no language.

```sh
make evals                                   # the cases on recorded model turns (and those of the answer judge), real tools, real rows; a separate group, not part of make test
make usage                                   # model calls, errors, tokens, cost and latency by model and purpose
make evals ARGS="--filter=step-limit"
```

The evals check the loop, the tools, the validation, the limits and the grounding. They say nothing about how well a model chooses tools or answers. Every model call attempt is traced in the `llm_calls` table (no prompt or completion text), provider failures are retried and then fall back to one other model, a conversation has a cost ceiling (placeholder prices: no price list was consulted), and every `/api` response carries an `X-Request-Id`: [docs/observability.md](docs/observability.md). The loop, the tool contract, the trust boundary for tool output and the evals: [docs/agent.md](docs/agent.md).

### Trying the chat without a model

`LLM_PROVIDER=rule_based` is a deterministic stand-in (ADR 0059, class `RuleBasedLlmClient`): it is a mock, not a model. It reads English keywords and numbers (a policy word gives `search_docs`; contact, book or reserve with `listing <id>` and an email gives `create_dealer_lead`; compare with ids gives `compare_listings`; a bare id gives `get_listing`; anything else is a listing search) and answers with what the tools returned. It lets you walk the HTTP flow, the storage and the confirmation by hand. The variable goes into the committed environment file of the environment, edited by the developer (`LLM_PROVIDER=rule_based`), then `make up`. It needs listings and documents (`make seed`, `make seed-docs`, `make index-docs`) and the migrations (`make artisan CMD="migrate"`).

```sh
B=http://127.0.0.1:8080/api/v1
# 1. ask: a conversation is created, its id is the only credential
curl -s $B/chat -H 'Content-Type: application/json' -d '{"message":"family SUV with all-wheel drive"}'
#    -> {"conversation_id":"<id>","answer":"Listings found: #18027 ...","listing_ids":[18027,...],"pending_action":null,...}
# 2. follow up on an id the answer returned (the id must have been returned by a tool in this conversation)
curl -s $B/chat -H 'Content-Type: application/json' -d '{"conversation_id":"<id>","message":"listing 18027"}'
# 3. a dealer-policy question: the answer carries citations
curl -s $B/chat -H 'Content-Type: application/json' -d '{"conversation_id":"<id>","message":"What is the powertrain warranty?"}'
# 4. propose a request to the dealer: the response carries a pending_action, and no lead exists yet
curl -s $B/chat -H 'Content-Type: application/json' -d '{"conversation_id":"<id>","message":"Please contact the dealer about listing 18027, name Jane Buyer, email jane.buyer@example.com"}'
#    -> "pending_action":{"id":"<action>","type":"create_dealer_lead","summary":"Send a request about ...","expires_at":"..."}
# 5. saying "yes" in the chat creates nothing
curl -s $B/chat -H 'Content-Type: application/json' -d '{"conversation_id":"<id>","message":"yes, confirm"}'
# 6. the user's call creates the lead; 7. a repeat answers the same and creates nothing more
curl -s -X POST $B/chat/<id>/actions/<action>/confirm      # {"id":"<action>","type":"create_dealer_lead","status":"confirmed","lead_id":1}
curl -s -X POST $B/chat/<id>/actions/<action>/confirm
# 8. restore the session: user messages and answers, no tool payloads
curl -s $B/chat/<id>
```

`POST .../decline` refuses the request instead. An action expires after 15 minutes (410) and a listing sold in the meantime gives 409. The walk-through was run on the local stack with the mock; the contact details of a request are stored (the conversation, the pending action, the lead) and not written to logs, see [docs/agent.md](docs/agent.md).

Environments and secrets: [envs/README.md](envs/README.md). Architecture: [docs/architecture.md](docs/architecture.md). `make help` lists all targets.

## Where an LLM is not used

The rule is [ADR 0072](docs/adr/0072-an-llm-is-used-only-where-deterministic-code-cannot-do-the-task.md): a model is used only where the task needs language understanding or generation that deterministic code cannot give, and never as the authority for facts, permissions, money, identity or side effects.

| Task | What does it | Where | Evidence |
|---|---|---|---|
| Filter, sort and paginate listings | SQL with indexes chosen by plans | `ListingController`, [docs/db-performance.md](docs/db-performance.md) | the deep cursor page reads 21 rows in 0.017 ms with the row-comparison bound, 100022 rows in 133.3 ms without it |
| Exact and keyword matching | full-text search (`tsvector`) | `ListingFullTextSearch`, [docs/retrieval-eval.md](docs/retrieval-eval.md) | `keyword` recall@10: full-text 1.000, hybrid 0.992, vector 0.915 (partly an artefact of the labels); overall full-text 0.706 ties hybrid 0.706; hybrid adds no empty results (0 against 12), not recall |
| What to re-embed, re-chunk, re-translate; duplicate events | content hashes and unique keys | `EmbeddingHash`, `processed_events`, [docs/events.md](docs/events.md) | `tests/Unit/Shared/EmbeddingHashTest.php`, `tests/Feature/Events/NotifyDealerTest.php` |
| Which listing ids and citations may appear in an answer | set membership against tool results | `Grounding`, [docs/agent.md](docs/agent.md) | `tests/Unit/Agent/FinalAnswerTest.php` |
| Which tools run; whether a lead exists | allow-list, JSON Schema, the user's own confirm call, email taken from the user's messages | `ToolExecutor`, `PendingActionService` | `tests/Feature/Agent/LeadConfirmationTest.php`, `CreateDealerLeadToolTest.php` |
| Comparison of listings, cost, limits | integer arithmetic | `CompareListingsTool`, `LlmPricing` | `tests/Feature/Agent/ListingToolsTest.php`, `tests/Unit/Shared/LlmPricingTest.php`, `tests/Feature/Agent/CostLimitTest.php` |
| Language of a search | stop-word and diacritics heuristic (wrong on short or mixed text, as documented) | `LanguageDetector` | `tests/Unit/Agent/LanguageDetectorTest.php` |
| Retries, fallback model, timeouts | code around the model | `ResilientLlmClient`, [docs/observability.md](docs/observability.md) | `tests/Unit/Shared/ResilientLlmClientTest.php` |

The model is for choosing a tool and its arguments from free text and for composing the answer in the user's language. There is no real model here: the model is a scripted fake or a rule-based mock, the embedder hashes words, the translator is a glossary and the answer judge is plumbing, so no number above is a model result. The first place a real semantic embedder would pay is the paraphrase queries, which score recall@10 0.000 to 0.036 in every search mode.

## Domain events and the dealer notification

A confirmed lead is written to a transactional outbox in the same transaction (`lead.created`, identifiers only), published at least once by `outbox:relay` (run every minute by the scheduler, which runs in the `scheduler` profile; `make relay`), and consumed by `leads:notify-dealer` (the `consumer` service of the `rabbitmq` profile; `make consume` runs it by hand), which mails the dealer once per event and marks the lead `sent`. Nothing is really sent: with the default `MAIL_MAILER=log` the mail is written to the log, and with the default `EVENT_BUS_DRIVER=log` the relay only logs the event and there is no consumer. The RabbitMQ path needs `make up COMPOSE_PROFILES=rabbitmq`, `EVENT_BUS_DRIVER=rabbitmq` and `make topology`; failed deliveries go through a retry queue to a dead-letter queue that `make replay-dlq` empties. The flow and its guarantees: [docs/events.md](docs/events.md); the runbook: [docs/runbooks/replay-dlq.md](docs/runbooks/replay-dlq.md).

### Indexes and locks

`make explain` explains the queries of `GET /api/v1/listings` on the database it runs against (it executes them; read-only) and prints the plan, the rows read and returned, the buffers and the median time per query. The indexes of `listings` were chosen with it on 200000 listings: [docs/db-performance.md](docs/db-performance.md). `listings:mark-sold {id}` marks a listing sold and closes its new leads, `leads:close-stale {--days=}` closes new leads older than `LEADS_STALE_DAYS` (30) in batches of `LEADS_CLOSE_BATCH` (500); both lock the listing and then the leads by ascending id and give up after `LEADS_LOCK_TIMEOUT_MS` (3000) of waiting: [docs/events.md](docs/events.md#locking).

## Project structure

```
app/Modules/      Listings, Knowledge, Agent, Leads: models, HTTP, console commands, jobs (ADR 0036)
app/Shared/       swap-point contracts and what more than one module needs: Embedding, Search, Translation,
                  Llm, VectorStore, Events, Outbox, Logging, Console (docs/architecture.md, "Modules")
app/Http, app/Providers, app/Models
bootstrap/app.php middleware (request id, trusted proxies), exception rendering; routes/ api, web, console (the schedule)
config/           one file per concern; every driver is an environment variable (ADR 0022)
database/         migrations, factories
docker/           php (Dockerfile: fpm and FrankenPHP, dev and prod), nginx, postgres
compose*.yaml     compose.yaml plus one overlay per environment (ADR 0009); optional services in compose.local.yaml
envs/             committed non-secret environment files, the secrets template, mocks (envs/README.md)
openapi/, graphql/ the REST contract and the GraphQL schema
resources/        golden sets of the retrieval evals, translation glossaries
tests/            Unit, Feature, Evals (recorded model turns), Fixtures
docs/             architecture and topic documents; adr/ (records), runbooks/
scripts/github/   scripts that apply the repository rules and environments
.github/workflows/ci.yml   the CI jobs
```

## Main commands

`make help` lists every target; each is a thin wrapper over `docker compose` for the environment in `ENV` (default `local`).

| Purpose | Commands |
|---|---|
| The stack | `make build`, `make up` (optional: `COMPOSE_PROFILES=redis,scheduler,rabbitmq`), `make down`, `make ps`, `make logs`, `make sh`, `make config` (validate the compose files of `ENV`), `make smoke` |
| Anything else in the container | `make artisan CMD="..."`, `make composer CMD="..."` |
| Data | `make seed`, `make embed`, `make translate`, `make seed-docs`, `make index-docs` (each replaces or backfills; see the sections above) |
| Quality of retrieval | `make retrieval-eval`, `make rag-eval`, `make explain` (query plans of the list endpoint) |
| Tests and evals | `make test` (`ARGS="--filter=Name"`), `make evals` (the agent evals, a group of their own) |
| Events | `make relay`, `make topology`, `make consume`, `make replay-dlq` ([docs/events.md](docs/events.md), [docs/runbooks/replay-dlq.md](docs/runbooks/replay-dlq.md)) |
| Operations | `make usage` (model calls, errors, tokens, cost), `make artisan CMD=app:ready` (database, migrations, vector extension, drivers), `make artisan CMD="listings:mark-sold 42"`, `make artisan CMD="leads:close-stale --days=30"` |
| Code quality | `make lint` (Pint check and PHPStan level 10), `make format`, `make phpstan`, `make psalm` (advisory), `make hooks` (once per clone), `make pre-commit` |
| Git housekeeping | `make sync` (after a PR is merged: update main, drop merged branches) |

```sh
make test ARGS="--filter=Health"   # tests matching a name
make evals ARGS="--filter=step-limit"
make format FILES="app/Models/User.php"
make phpstan ARGS="app/Models"     # PHPStan alone, with extra arguments
```

Static analysis covers `app`, `database` and `routes`: PHPStan (with Larastan) at level 10 is required, Psalm with its Laravel plugin and taint analysis is advisory and never blocks a merge.

Tests use Pest and run inside the `app` container against a separate database, `car_agent_test`. It is created next to the main one when the Postgres volume is first initialised; `tests/TestCase.php` refuses to run against any database whose name does not end in `_test`. The agent evals replay recorded model turns (no network, no secrets) and run in CI as the `evals` job.

Runbooks: [replaying the dead-letter queue](docs/runbooks/replay-dlq.md), [rotating the model key](docs/runbooks/rotate-llm-key.md), [re-embedding after a model or dimension change](docs/runbooks/reindex-embeddings.md).

## Documentation

| Document | What it covers |
|---|---|
| [docs/architecture.md](docs/architecture.md) | Services, images, environments, modules, data model, API, swap points, configuration |
| [docs/agent.md](docs/agent.md) | The agent loop, tools, the trust boundary, conversations, the evals |
| [docs/observability.md](docs/observability.md) | The trace of model calls, request id, logs, cost ceiling, retention |
| [docs/events.md](docs/events.md) | The outbox, the consumer, the retry and dead-letter queues, locking |
| [docs/vector-search.md](docs/vector-search.md), [docs/retrieval-eval.md](docs/retrieval-eval.md) | Embeddings, HNSW, hybrid search and its measured quality |
| [docs/rag.md](docs/rag.md) | Dealer documents: chunking, retrieval, citations |
| [docs/multilingual.md](docs/multilingual.md) | Translation at write time, search in French and Spanish |
| [docs/db-performance.md](docs/db-performance.md) | Indexes of the list endpoint, chosen by measured plans |
| [docs/deployment-aws.md](docs/deployment-aws.md) | A design for AWS: nothing is deployed |
| [docs/runbooks/](docs/runbooks) | Replay the DLQ, rotate the model key, re-embed |
| [docs/adr/README.md](docs/adr/README.md) | Index of the architecture decision records |
| [envs/README.md](envs/README.md) | Environment files, secrets, load order |
| [openapi/openapi.yaml](openapi/openapi.yaml), [graphql/schema.graphql](graphql/schema.graphql) | The REST contract and the GraphQL schema |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Commit messages, branches, pull requests |

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

TBD
