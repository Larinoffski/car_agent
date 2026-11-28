# 0031. Mocked keys in a committed file

## Status

Accepted

## Date

2026-11-27

## Context

A fresh clone must start without secrets: compose interpolates every variable with `:?` (ADR 0025), including those of optional services, and tests and CI run without secrets (ADR 0012). The stack now needs keys no developer has yet: a RabbitMQ user and password for the local profile, and API keys of LLM providers whose clients are still stubs (ADR 0022). Empty placeholders in the secrets file would make the first `make up` fail on `:?`; asking everyone to invent values adds nothing. This extends ADR 0011 (local secrets) and ADR 0012.

## Decision

- `envs/mock.env` is committed and holds obviously fake values (`mock`) for every key the stack would otherwise miss, each commented.
- It is loaded for `local` and `test` only: after `envs/<env>.env` and before `envs/secrets/<env>.env`, both in the `--env-file` list of the Makefile and in `env_file` of `compose.local.yaml` and `compose.test.yaml`. A real value in the secrets file overrides the mock.
- It is never loaded for `staging` and `production`: a missing deployed secret must fail, not fall back to a mock.
- It holds no real secret. A real key goes into `envs/secrets/<env>.env`; `envs/secrets.env.example` lists those keys commented out, because an empty value would override the mock with an empty one.

## Alternatives considered

- Defaults in `config/*.php` only: works for application keys, but compose interpolation needs the values in the environment, and a default hides a missing key in every environment.
- Empty placeholders in `envs/secrets.env.example`: the first `make up` fails until the developer fills them with invented values.
- Mocks inside `envs/local.env` and `envs/test.env`: those files are edited only with permission, and the mock values would be mixed with real configuration.

## Consequences

A fresh clone runs `make up` and `make test` with no secrets and no accounts. Adding a service that needs a credential means adding a mocked value to `envs/mock.env`. The mock has no authority: a stub driver fails by itself, so a mock key never lets a call reach a real provider. Staging and production stay strict because the file is not on their load path.
