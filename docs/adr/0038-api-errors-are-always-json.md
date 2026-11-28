# 0038. Every /api response is JSON, errors included

## Status

Accepted

## Date

2026-11-27

## Context

Laravel renders an error as JSON only when the request sends `Accept: application/json`. A client that omits it (curl, an HTTP library, a browser) gets an HTML error page from an API.

## Decision

`bootstrap/app.php` makes `shouldRenderJsonWhen` true for every request under `api/*` as well as for requests that expect JSON. 404, 405, 422 and 500 all return JSON with a `message`; 422 adds `errors` by field. The shapes are `Error` and `ValidationError` in `openapi/openapi.yaml`.

## Alternatives considered

- Require `Accept: application/json` from clients: pushes a Laravel detail onto every consumer.
- A middleware forcing the header: works, but exceptions raised before the router (a 404 for an unknown path) bypass route middleware.

## Consequences

Clients can rely on one error format. With `APP_DEBUG` on, the JSON also carries the exception and trace, as Laravel does; production keeps it off.
