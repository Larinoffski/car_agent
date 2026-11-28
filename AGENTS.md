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

TBD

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
