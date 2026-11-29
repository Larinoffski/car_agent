<?php

use App\Http\Middleware\SingleJsonGraphQLOperation;
use GraphQL\Validator\Rules\DisableIntrospection;
use Nuwave\Lighthouse\Http\Middleware\AcceptJson;

/*
 * Only what differs from the package defaults (vendor/nuwave/lighthouse/src/lighthouse.php); the rest is merged in
 * per top-level key, so each key given here replaces the whole default of that key. The schema is graphql/schema.graphql.
 * Decisions: docs/adr/0060-graphql-is-offered-next-to-rest-for-reading-listings.md.
 */
return [

    /*
    | One route, POST (and GET) /graphql, no IDE page. The rate limit is the one of the REST listing search. The first
    | middleware is Lighthouse's: JSON answers whatever the Accept header says. There is no authentication (ADR 0037).
    */
    'route' => [
        'uri' => '/graphql',
        'name' => 'graphql',
        'middleware' => [
            AcceptJson::class,
            'throttle:listing-search',
            SingleJsonGraphQLOperation::class,
        ],
    ],

    /*
    | The schema (about 130 lines) is parsed on every request. The package caches the parsed schema in a file that
    | `php artisan lighthouse:cache` writes; nothing writes it here, so an edited schema takes effect at once, in an
    | image that ships a cache file as well as in tests. Octane keeps nothing of it between requests (ADR 0060).
    */
    'schema_cache' => [
        'enable' => env('LIGHTHOUSE_SCHEMA_CACHE_ENABLE', false),
        'path' => env('LIGHTHOUSE_SCHEMA_CACHE_PATH', base_path('bootstrap/cache/lighthouse-schema.php')),
    ],

    /*
    | A listing with its dealer is the deepest the schema goes: depth 1, so 2 leaves room for one more level. One search
    | with every field selected costs 25 + 20 = 45 (SearchListings::complexity), so the limit of 60 lets through
    | one search, or two that select few fields, and refuses a third.
    | Introspection is a tool for developers: on in local and testing only. The full introspection query of IDE
    | tools nests deeper than the depth limit; they can read graphql/schema.graphql instead.
    */
    'security' => [
        'max_query_complexity' => 60,
        'max_query_depth' => 2,
        'disable_introspection' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
            ? DisableIntrospection::DISABLED
            : DisableIntrospection::ENABLED,
    ],

    /*
    | No automatic persisted queries: a client sends the query text.
    */
    'persisted_queries' => false,
];
