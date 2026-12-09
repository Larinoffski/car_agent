# openapi/

`openapi.yaml` is the API contract and the source of truth: an API change starts here.

## Viewing

`make up` (ENV=local) starts Swagger UI at http://localhost:8081, reading `openapi.yaml` from this directory.

## Validation

Feature tests in `tests/Feature/Api` validate every response against `openapi.yaml` with `hotmeteor/spectator` (`assertValidResponse(<status>)`, configured in `tests/Pest.php`; ADR 0041). A response that differs from the contract, or a spec that is not valid YAML, fails `make test`. Requests are not validated. A linter for the spec itself is not configured yet.

## Languages

`GET /api/v1/listings/search` takes `lang` (`en`, `fr`, `es`) and answers with `meta.lang`; a hit of a French or Spanish search carries `translation`. The translations are made by `listings:translate` (docs/multilingual.md).

## GraphQL

`POST /graphql` has its own schema, `graphql/schema.graphql`, and is not part of this contract (ADR 0060): `openapi.yaml` describes the REST API only, and the tests in `tests/Feature/GraphQL` pin the GraphQL one.
