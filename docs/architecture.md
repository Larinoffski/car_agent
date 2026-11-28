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
| `frankenphp-*` | `octane:start --max-requests=1`, root (ADR 0030) | `octane:start`, runs as `www-data` |

The ZTS base comes from the official FrankenPHP image (ADR 0029).

## Environments

`make <target> ENV=<env>` runs `compose.yaml` + `compose.<env>.yaml`.

```
compose.yaml          app, nginx, postgres (healthcheck, pgdata volume, init.sql: vector extension, test database)
  + compose.local.yaml        dev target, code mount, ports on 127.0.0.1, Xdebug switch, swagger-ui
  + compose.test.yaml         dev target, code mount, no ports; CI uses it too
  + compose.staging.yaml      prod target
  + compose.production.yaml   prod target
```

| Port (local) | Service |
|---|---|
| 8080 | nginx |
| 8081 | swagger-ui |
| 5432 | postgres |

Xdebug: off by default, `make up XDEBUG_MODE=debug` turns it on.

Runtime: `fpm` by default, from `APP_RUNTIME` in the committed env file of the environment. A variable on the make command line overrides it without editing the file: `make build up APP_RUNTIME=frankenphp`. Pass it to every `make` call that builds or recreates containers (`build`, `up`); `make test` and `make lint` do not depend on it.

Tests: `make test` runs Pest in the `app` container of the running stack. Locally that is the `local` stack with the settings in `phpunit.xml` switching the application to `testing` and to the `car_agent_test` database in the same Postgres container (ADR 0006); CI runs the `test` environment, where that database is the only one.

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

## Data flow

1. A request reaches nginx on port 8080.
2. nginx passes it to `app`: under `fpm` over FastCGI to php-fpm, always with `public/index.php` as the script; under `frankenphp` as an HTTP request to Octane on port 8000.
3. Laravel handles it and reads or writes PostgreSQL. Under Octane the application stays booted between requests, so code must not keep per-request state in singletons or static properties (ADR 0022).

Decisions behind this design are recorded in [adr/](adr/).
