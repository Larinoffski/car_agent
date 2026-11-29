# 0060. GraphQL is offered next to REST for reading listings

## Status

Accepted

## Date

2026-11-29

## Context

The read API is REST (ADR 0021, 0037) and its contract is `openapi/openapi.yaml`. A client that wants the listing and its dealer, or only the id and the score of each hit, gets the whole resource or has to make a second call. GraphQL lets the client choose fields and depth, and listings with their dealer are a small graph. The project is a backend showcase, so one read path over GraphQL next to REST is worth having, as long as it stays thin and does not become a second place for rules.

A GraphQL endpoint is open to an expensive query in a way a fixed REST route is not: the client writes the query. The search runs the embedder and an index scan per call (ADR 0045), and the endpoint is public (ADR 0037).

## Decision

- Package: `nuwave/lighthouse` 6.74.1 (with `webonyx/graphql-php` 15.39.0, `laragraph/utils`, `thecodingmachine/safe` and `haydenpierce/class-finder`). It installs on Laravel 12 and PHP 8.4 without changing any existing dependency.
- One operation: `Query.searchListings(query: String!, mode: SearchMode = HYBRID, filter: ListingFilter, limit: Int = 10): [ListingHit!]!`, at `POST /graphql` (Lighthouse also answers `GET`, which is safe: the schema has no mutation). The schema is `graphql/schema.graphql`, committed; types are `ListingHit` (the fields of the REST `ListingResource` plus `score`), `Dealer` (id, name, city, province; no phone or email, as ADR 0037), the input `ListingFilter` and the enums `SearchMode`, `BodyType`, `Transmission`, `FuelType`. An enum value is the value of the PHP enum in capitals (`PLUG_IN_HYBRID`); a test compares both lists. No mutations, no subscriptions, no other queries.
- The resolver `App\Modules\Listings\GraphQL\SearchListings` holds no rule of its own. It validates the arguments with `ListingSearchRules` (extracted from `ListingSearchRequest` and `ValidatesListingFilters`, which use it too) and `UnsafeText` (extracted from `RejectsUnsafeText`), calls `ListingSearch`, and shows each hit through `ListingSearchHitResource`, so the two APIs return the same ids, order, scores and field values. Invalid input is a GraphQL error with `extensions.validation` by argument name (`query`, `filter.make`, `limit`), never a 500.
- No N+1: the dealer comes from the eager load that `ListingHitLoader` already does, and the listing query never selects `embedding` or `search_vector`. A test counts the SQL statements for 2 and for 10 hits.
- Limits, in `config/lighthouse.php`: `security.max_query_depth` 2 (the deepest the schema goes is 1); `security.max_query_complexity` 60, where a search costs 25 plus its fields (`SearchListings::complexity`), so one search with every field (45) or two that select few fields fit and a third does not; no persisted queries.
- Introspection is on in `local` and `testing` and off elsewhere (`security.disable_introspection`, decided from `APP_ENV`). No GraphQL IDE or playground route is installed. The full introspection query of IDE tools is deeper than the depth limit, so they read `graphql/schema.graphql`.
- A batch (a JSON list of operations) is refused with 400 and a multipart body with 415 by `App\Http\Middleware\SingleJsonGraphQLOperation`: one request would otherwise run many searches for one count of the rate limit.
- The route uses the named limiter `listing-search`, so a client address has one allowance for listing search whichever API it uses (the counter is shared with `GET /api/v1/listings/search`; the knowledge search keeps its own).
- Every `/graphql` response is JSON, errors included (ADR 0038): `bootstrap/app.php` adds `graphql` to `shouldRenderJsonWhen`, and Lighthouse's `AcceptJson` middleware sets the header. GraphQL errors answer 200 with an `errors` list, as the protocol does; the rate limit (429), a batch (400) and a multipart body (415) answer their own status. With `APP_DEBUG` off an error that is not the client's fault says `Internal server error` and carries no message, file or trace; the package adds them only when `APP_DEBUG` is on.
- Octane: Lighthouse registers its `GraphQL`, `ASTBuilder`, `SchemaBuilder`, `TypeRegistry` and `ErrorPool` as container singletons. None is resolved at boot (the provider resolves `GraphQL` lazily, inside a closure), so with Octane they live in the sandbox of one request and are dropped with it; `ErrorPool` and the field-value registry are cleared at the start of each execution anyway. The schema cache is off (`LIGHTHOUSE_SCHEMA_CACHE_ENABLE`, default false): the schema of about 130 lines is parsed per request, and no cache file can go stale. The resolver and the rules hold no request state.
- REST stays the primary contract and the only way to run commands: the chat and the confirmation of an action are not offered over GraphQL. `openapi/openapi.yaml` does not describe `/graphql`; the schema file is its contract, and `tests/Feature/GraphQL` pins it.

## Alternatives considered

- REST only: nothing new to keep equal, but a client cannot choose fields, and the showcase has no GraphQL.
- GraphQL for everything, chat included: a second contract for commands whose safety (ADR 0058) is written for REST, and a mutation surface the MVP has no use for.
- `rebing/laravel-graphql` or `webonyx/graphql-php` directly: code-first types in PHP; more code for a schema of seven types, and the schema would not be one readable file. Lighthouse reads the SDL and runs the resolver we write.
- Lighthouse's own `@paginate`, `@hasMany` and `@where` directives over Eloquent: less PHP, but the search would bypass `ListingSearch`, its rules and its modes, and the dealer would be loaded by a second mechanism.
- Cost limits per field with `@complexity` on `dealer`: not needed, a plain field costs 1 and the search is the only expensive one.
- A separate rate limiter for GraphQL: a client could double its allowance by using both APIs, and the search behind both costs the same.

## Consequences

Two surfaces show the same data, so a change to a listing field is made in `ListingResource` and the SDL; the equality test fails when only one is changed. The validation rules and the unsafe-text check each live once. The depth and complexity limits fit this schema: a bigger schema, a nested list or a second search field needs them revisited, and the numbers in `config/lighthouse.php` say how they were derived.

Lighthouse adds the types of its built-in directives (`SortOrder`, `OrderByClause`, `Trashed` and others) to the schema, so introspection lists them although nothing uses them. A rejected query (depth, complexity, syntax) still counts for the rate limit, because the limiter runs before the parser. The package brings four dependencies; `composer audit` reports advisories on three others that were already there (the Symfony components), none on the new ones.
