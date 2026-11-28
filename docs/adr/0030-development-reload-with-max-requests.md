# 0030. Development reload with `--max-requests=1`

## Status

Accepted

## Date

2026-11-27

## Context

Octane keeps the application booted between requests, so code changes on the mounted host directory are not picked up. `octane:start --watch` restarts workers on file changes but needs Node and chokidar; the image has no Node (ADR 0021: API first, no frontend build).

## Decision

- The `frankenphp-dev` target starts Octane with `--max-requests=1`: a worker is replaced after every request and boots the current code.
- Production (`frankenphp-prod`) keeps the Octane default of 500 requests.
- No Node, no `--watch`, no extra file watcher.

## Alternatives considered

- `--watch`: reloads on change, but adds Node and chokidar to the image for one flag.
- Restart the `app` container after every edit: nothing to configure, but slow and easy to forget.

## Consequences

Edits apply without a restart, but a worker boots before the next request, so the first request after an edit may still run the previous code; the second sees the new one. Every request boots the framework, so the development runtime is slower than the production one and benchmarks must use the prod target. Because each request gets a fresh application, state leaking between requests (ADR 0022) is not visible in development: it is checked by the tests and in the prod target.
