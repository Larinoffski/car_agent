# 0034. Optional services live in the local overlay behind profiles

## Status

Accepted

## Date

2026-11-27

## Context

ADR 0022 runs services of non-default options as compose profiles. Compose interpolates the whole merged file even for inactive profiles, and CI validates `staging` and `production` with only `APP_KEY` and `DB_PASSWORD` (ADR 0025, ADR 0026). A service with a `:?` variable in `compose.yaml` would therefore break `make config` there.

## Decision

- `redis`, `horizon` and `rabbitmq` are defined in `compose.local.yaml`, not in `compose.yaml`, and enabled by `COMPOSE_PROFILES` (`make up COMPOSE_PROFILES=redis,rabbitmq`). Plain `make up` starts none of them.
- Profile `redis`: the `redis` service and `horizon`, which runs `php artisan horizon` from the `app` build, `env_file`, environment and volumes, for `QUEUE_CONNECTION=redis`. Laravel Horizon installs on Laravel 12 without upgrading any dependency. The Redis client is `predis`, since the images have no `ext-redis`.
- Profile `rabbitmq`: the `rabbitmq` service with the management UI published on `127.0.0.1:15673` only. The default broker ports are not published: another project's broker holds 5672 and 15672 on the same host, and the application reaches the broker by service name inside the compose network.
- Per ADR 0025: `RABBITMQ_USER` and `RABBITMQ_PASSWORD` are `:?`, defined in `envs/mock.env` (ADR 0031); the overlay sets the service hosts (`REDIS_HOST`, `RABBITMQ_HOST`) in the `app` environment.
- Staging and production define no optional services here; their brokers and caches belong to the platform.

## Alternatives considered

- Services in `compose.yaml` with `:-` defaults: contradicts ADR 0025 and gives a deployed environment a default password.
- A separate `compose.optional.yaml` file: one more file in every `docker compose -f` list for no gain over the overlay that is already local-only.
- Publishing the default ports for convenience: clashes with the broker already running on the host.

## Consequences

`make config` passes for all four environments with the same variables as before. A developer who needs the broker or Redis from a host-side tool has no published port and uses the container (`docker compose exec`) or adds a mapping locally.
