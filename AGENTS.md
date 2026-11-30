# AGENTS.md

Guidance for AI coding agents (Claude Code, Codex, Cursor) and humans working in this repository.

## Overview

Car marketplace assistant on Laravel 12. It searches listings (full-text, vector and hybrid search), retrieves passages from dealer documents, and runs an LLM agent with tool calling on top of both; the agent creates a dealer lead only after the user confirms. PostgreSQL with pgvector is the primary database and the default vector store. Every external technology sits behind a driver selected by one environment variable (`docs/adr/0022-switchable-drivers.md`); the defaults need no optional service and no secret.

## Commands

Everything runs in Docker. Nothing is installed on the host: no language runtimes, package managers or build tools.

- Run commands via `make <target>` or `docker compose exec app <cmd>`.
- `make help` lists the available targets.
- `make lint` (Pint check and PHPStan) must pass before a change is reported as done; `make format` formats code.
- PHPStan runs at level 10 on `app`, `database` and `routes`. Do not lower the level, add ignores or a baseline without asking.
- `make psalm` is a second, advisory analyser; its findings do not block a merge.

## Project structure

- `app/Modules/<Module>` — domain code, one directory per module, each with its `<Module>ServiceProvider`:
  - `Listings` — dealers and listings, the listing search (full-text, vector, hybrid), listing embeddings and translations.
  - `Knowledge` — dealer documents: chunking, indexing, passage retrieval with citations.
  - `Leads` — dealer leads, their locking and the `lead.created` notification to the dealer.
  - `Agent` — the agent loop, its tools, stored conversations, the chat API, the answer judge.
- `app/Shared` — what more than one module needs: contracts and their drivers in `Embedding`, `Search`, `Translation`, `Llm`, `VectorStore`, `Events` and `Outbox`, plus `Http`, `Logging`, `Retrieval` and `Console`. A new swap-point driver goes next to its contract there and is bound in `app/Shared/SharedServiceProvider.php`.
- Dependencies: `Listings` depends on no other module; `Knowledge` and `Leads` use `Listings` (models, enums); `Agent` uses all three. Modules import each other's models and enums as well as services, so do not add a dependency in the opposite direction.
- `app/Http`, `app/Providers`, `app/Models` — application-level HTTP, providers and models; `routes/`, `config/`, `bootstrap/app.php` — routing and configuration.
- `database/migrations` — migrations; `database/factories`, `database/seeders` — factories and seeders.
- `tests/Unit` — no framework; `tests/Feature` — boots the application, grouped by module, with `tests/Feature/Concurrency` for lock and race tests; `tests/Evals` — agent and judge evals on recorded model turns (`make evals`); `tests/Fixtures` — recorded data.
- `openapi/openapi.yaml` (REST) and `graphql/schema.graphql` (GraphQL) — API contracts; change them together with the endpoint.
- `docs/` — topic documents; `docs/adr/` — ADRs; `docs/runbooks/` — operational runbooks.
- `docker/`, `compose*.yaml` — images and the compose base with one overlay per environment; `envs/` — committed non-secret environment files; `scripts/github/` — scripts for repository rules and environments.

## Conventions

- Everything committed to the repo is in English: code, comments, commit messages, docs.
- A new file follows the pattern of its neighbours: structure, naming scheme, headings. File names without spaces.
- DRY: knowledge lives in one place; similar-looking code is not duplication by itself.
- Simplest code that passes the tests; no abstraction, option or layer without a current use.
- An interface only where there are two implementations or a deliberate swap point recorded in an ADR.
- One class, one responsibility; depend on contracts bound in the container, not on concrete classes.
- Follow `CONTRIBUTING.md`: commit messages, branches, PRs.
- Architecture decisions are recorded in `docs/adr/` (copy `docs/adr/template.md`).

## Communicating with the developer

- Call files, jobs and tools by their real names and paths: `.github/workflows/ci.yml`, the `compose` job, `make config` — never "the YAML", "the workflow file" or other improvised shorthand.
- Do not invent new names for existing things; use the names already present in the repo. When referring to a construct for the first time, name the file and line or section it lives in.

## Testing

- Test first: write a failing test, then the code that makes it pass.
- Run tests via `make test` (the stack must be up); a subset: `make test ARGS="--filter=Name"`.
- Tests are written with Pest. `tests/Feature` holds tests that boot the application (bound to `Tests\TestCase` in `tests/Pest.php`); `tests/Unit` holds tests that need no framework.
- Tests run against the `car_agent_test` database. `tests/TestCase.php` refuses any database whose name does not end in `_test`; do not weaken that check.
- Settings that switch the local stack into test mode live in `phpunit.xml` as `<server>` entries, not `<env>`.

## Security

- Never read, print or edit secrets: `envs/secrets/` (local secrets), `.env`, `.env.*`. Committed `envs/<env>.env` files may be read; edit one only with the developer's explicit permission, asked for per change. `*.example` templates are fine to read and edit.
- TBD
