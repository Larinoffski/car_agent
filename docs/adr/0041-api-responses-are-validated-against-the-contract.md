# 0041. Feature tests validate responses against openapi.yaml

## Status

Accepted

## Date

2026-11-27

## Context

ADR 0021 makes `openapi/openapi.yaml` the source of truth, which holds only if code and contract cannot drift unnoticed.

## Decision

Feature tests under `tests/Feature/Api` call `assertValidResponse(<status>)` from `hotmeteor/spectator` (dev dependency, installed without changing any other dependency). `tests/Pest.php` points it at `openapi/openapi.yaml`. Every success and error response a test receives must match the schema of that status.

## Alternatives considered

- `osteel/openapi-httpfoundation-testing`: validates through `league/openapi-psr7-validator`, which is OpenAPI 3.0 only, and would need a PSR-7 bridge.
- Hand-written JSON structure assertions: they restate the contract and drift from it.

## Consequences

A response that differs from the contract fails the test, and so does a contract that is not valid YAML. Requests are not validated against the contract.
