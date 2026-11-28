# 0037. The read API is public in the MVP

## Status

Accepted

## Date

2026-11-27

## Context

The listings read API serves the agent and a demo. Nothing in it is private: listings are public marketplace data, and the dealer fields it exposes (id, name, city, province) are what a marketplace page shows. Authentication would add a package, token handling and a user flow that the MVP has no use for.

## Decision

- `GET /api/v1/listings` and `GET /api/v1/listings/{id}` need no credentials. No Sanctum or other auth package is installed.
- Dealer phone and email are not part of the response.
- Writes (leads and later endpoints) are decided separately; this ADR covers read endpoints only.

## Alternatives considered

- Sanctum tokens: standard, but nothing to protect yet and a demo needs a login first.
- A shared API key header: cheap, but a secret to manage in every environment for no protection of private data.

## Consequences

Anyone who reaches nginx can read all active and sold listings, and can load the database with expensive filters; rate limiting is not in place. Authentication has to be added before any endpoint exposes private data or accepts writes.
