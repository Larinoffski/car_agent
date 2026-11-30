# envs/

Per-environment configuration. Files here are committed and contain no secrets.

| File | Purpose |
|---|---|
| `secrets.env.example` | Template for a secrets file in `secrets/` |
| `secrets/` | Local secrets, ignored by git (only `.gitkeep` is tracked) |
| `local.env` | Local development |
| `test.env` | Test run; CI uses it too |
| `mock.env` | Mocked values for keys the stack would otherwise miss; `local` and `test` only |
| `staging.env`, `production.env` | Deployed environments |

## Secrets

- `local`: `$(SECRETS_DIR)/local.env`, inside the repo but ignored by git. `SECRETS_DIR` defaults to `envs/secrets`. Start from `secrets.env.example`.
- `test` (and CI): no secrets needed; LLM calls use recorded fixtures, and the mocked keys of `mock.env` are not secrets. The database is disposable, so its password sits in `envs/test.env`. CI secrets, if needed, come from GitHub Secrets.
- `staging`, `production`: injected at deploy time from the platform secret store. No secret files on disk. A local run of the prod image may read `$(SECRETS_DIR)/<env>.env`.

## Load order

`envs/<env>.env` → `envs/mock.env` (`local` and `test` only) → `$(SECRETS_DIR)/<env>.env` (if present) → environment variables of CI or the orchestrator. A later source overrides an earlier one, so a real secret overrides a mock (ADR 0031).

```
make <target> ENV=<env>          (default: local)
   │
   ├── envs/<env>.env                  required, in git, non-secret
   ├── envs/mock.env                   ENV=local and ENV=test only, in git, mocked keys
   └── $(SECRETS_DIR)/<env>.env        optional, in the repo but ignored by git, secrets
          │
          ├──▶ docker compose --env-file   → ${VAR} in compose files (postgres gets POSTGRES_* from DB_*)
          └──▶ app env_file                → container environment → php-fpm (clear_env = no) → env()
```

There is no `.env` in the application root.

## Local setup

1. Copy the secrets template:
   ```sh
   cp envs/secrets.env.example envs/secrets/local.env
   ```
2. Fill in the secrets:

   | Key | How to get |
   |---|---|
   | `DB_PASSWORD` | any value, e.g. `openssl rand -base64 24`; set before the first `make up` |
   | `APP_KEY` | `base64:` followed by `openssl rand -base64 32`, set before the first `make up`: compose refuses every command while it is empty (ADR 0025), so the stack cannot generate it for you. `make artisan CMD="key:generate --show"` prints a key of the same form once a stack is up. |

3. Optional real keys, only if you have them (not needed to run the stack, see `mock.env`):

   | Key | How to get |
   |---|---|
   | `ANTHROPIC_API_KEY` | Anthropic console; used with `LLM_PROVIDER=anthropic` |
   | `OPENAI_API_KEY` | OpenAI platform; used with `LLM_PROVIDER=openai` or `EMBEDDING_PROVIDER=openai` |
   | `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | any values; the local `rabbitmq` profile creates the broker with them |

   The template lists them commented out: an empty value would override the mock with an empty one.
4. `make build`, `make composer CMD=install`, `make up`

## Where a variable goes

- Non-secret configuration, including the driver switches of ADR 0022 (`EVENT_BUS_DRIVER`, `QUEUE_CONNECTION`, `CACHE_STORE`, `LLM_PROVIDER`, …): the committed `envs/<env>.env`, edited by the developer (ADR 0010).
- Mocked placeholders for keys the stack would otherwise miss: `mock.env`.
- Real secrets: the secrets file, and only the keys listed in `secrets.env.example`.

## Mocked keys

`mock.env` holds obviously fake values (`mock`) for every key the stack needs but a fresh clone does not have, so compose interpolation and the application start without secrets. It is loaded for `local` and `test` only, never for `staging` and `production`, and holds no real secret (ADR 0031). Add a key there when a new service or provider needs one. `APP_KEY` of the `test` stack is a mock set in `compose.test.yaml`, not here: the tests replace it per run, but the Octane worker needs one to boot.
