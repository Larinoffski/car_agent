# Architecture

## Context

TODO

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
| `rabbitmq` | `rabbitmq` | Local, profile `rabbitmq`: broker for `EVENT_BUS_DRIVER=rabbitmq`; management UI on 127.0.0.1:15673. |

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
                              optional services behind profiles (redis, horizon, rabbitmq)
  + compose.test.yaml         dev target, code mount, no ports; CI uses it too
  + compose.staging.yaml      prod target
  + compose.production.yaml   prod target
```

| Port (local) | Service |
|---|---|
| 8080 | nginx |
| 8081 | swagger-ui |
| 5432 | postgres |

Dev containers: `app` and `horizon` run as `${HOST_UID}:${HOST_GID}`, exported by the Makefile from `id -u` and `id -g`, so the files they write into the mounted checkout belong to the host user (ADR 0035). The dev targets set `COMPOSER_HOME=/tmp/composer` and, for FrankenPHP, make `/data` and `/config` writable for that uid. This is why `docker compose` must be called through `make`.

Smoke check: `make smoke` runs `curl` in the `nginx` container against `http://127.0.0.1/up`, so the request goes through nginx and needs no published port; it fails unless the status is 200. CI job `smoke` of `.github/workflows/ci.yml` runs it for both runtimes with `ENV=test`.

Xdebug: off by default, `make up XDEBUG_MODE=debug` turns it on.

Runtime: `fpm` by default, from `APP_RUNTIME` in the committed env file of the environment. A variable on the make command line overrides it without editing the file: `make build up APP_RUNTIME=frankenphp`. Pass it to every `make` call that builds or recreates containers (`build`, `up`); `make test` and `make lint` do not depend on it.

Tests: `make test` runs Pest in the `app` container of the running stack. Locally that is the `local` stack with the settings in `phpunit.xml` switching the application to `testing` and to the `car_agent_test` database in the same Postgres container (ADR 0006); CI runs the `test` environment, where that database is the only one.

## Swap points

ADR 0022 lists them; one environment variable selects each implementation, code does not change. The defaults need no optional service and no secret. Where Laravel has a driver system it is used as is; elsewhere `App\Shared\SharedServiceProvider` binds the implementation chosen by config (ADR 0032, 0033). Options without an implementation are stubs that throw `App\Shared\DriverNotImplemented`.

| Concern | Variable | Default | Other options | Code |
|---|---|---|---|---|
| Queue | `QUEUE_CONNECTION` | `database` | `redis` (Horizon, profile `redis`) | Laravel |
| Cache, sessions | `CACHE_STORE`, `SESSION_DRIVER` | `database` | `redis` (profile `redis`) | Laravel |
| Full-text search | `SCOUT_DRIVER` | `database` | `elasticsearch` (stub engine) | Laravel Scout, `App\Shared\Search` |
| Vector store | `VECTOR_STORE` | `pgvector` | `elasticsearch`, `qdrant` (stubs) | `App\Shared\VectorStore\VectorStore`, `config/vector.php` |
| Embeddings | `EMBEDDING_PROVIDER`, `EMBEDDING_DIMENSIONS` | `fake`, 256 | `openai` (stub) | `App\Shared\Embedding\Embedder`, `config/embedding.php` |
| LLM | `LLM_PROVIDER` | `fake` | `anthropic`, `openai` (stubs) | `App\Shared\Llm\LlmClient`, `config/llm.php` |
| Domain events | `EVENT_BUS_DRIVER` | `log` | `rabbitmq` (profile `rabbitmq`) | `App\Shared\Events\EventBus`, `config/eventbus.php` |

A driver is switched by setting its variable in the committed `envs/<env>.env` (non-secret configuration, ADR 0010); the secrets file holds only secrets.

Optional services run as compose profiles defined in `compose.local.yaml` (ADR 0034) and enabled through `COMPOSE_PROFILES`: `redis` (Redis and Horizon) and `rabbitmq`. Plain `make up` starts none of them. Staging and production define none.

Keys the stack would otherwise miss (the RabbitMQ user and password, provider API keys) come from the committed `envs/mock.env` for `local` and `test`; real values in the local secrets file override them (ADR 0031).

The fake LLM client holds a scripted queue and the requests it received, so it is bound per request, not as a singleton: nothing leaks between requests of an Octane worker.

## Configuration

No `.env` in the application root (ADR 0004). The same files feed compose and the container:

```
envs/<env>.env ──┐
                 ├──▶ make ──▶ docker compose --env-file   → ${VAR} in compose files (e.g. POSTGRES_* from DB_*)
~/.config/       │
car_agent/       └──▶ compose.<env>.yaml env_file          → app container environment
<env>.env (optional, secrets)
                                                             │
                                                             ▼
                                         php-fpm workers (clear_env = no) or Octane → Laravel env()
```

Details: [envs/README.md](../envs/README.md).

## Trusted proxies

nginx is the only peer of `app` (the app ports are not published). `bootstrap/app.php` trusts `X-Forwarded-*` only from private address ranges (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`), where every compose network lives: the exact subnet of a compose network is assigned at start, so a single address cannot be configured, and `*` would also trust a client that reached the app directly. A peer outside those ranges has its forwarded headers ignored. Because private peers are trusted, nginx is the edge and overwrites the headers instead of appending to a client-supplied chain: `X-Forwarded-For` is `$remote_addr` and `X-Forwarded-Proto` is `$scheme`, as proxy headers for `frankenphp` and as FastCGI parameters for `fpm`. Without that, a client coming through the Docker gateway (a private address) could set its own address. Behind a load balancer the trusted list and these two lines are the place to change.

## Data flow

1. A request reaches nginx on port 8080.
2. nginx passes it to `app`: under `fpm` over FastCGI to php-fpm, always with `public/index.php` as the script; under `frankenphp` as an HTTP/1.1 request to Octane on port 8000 over a reused connection, with the upstream `Server` header hidden.
3. Laravel handles it and reads or writes PostgreSQL. Under Octane the application stays booted between requests, so code must not keep per-request state in singletons or static properties (ADR 0022).

Decisions behind this design are recorded in [adr/](adr/).
