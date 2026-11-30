<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spectator\Spectator;
use Tests\TestCase;

// Feature tests boot the Laravel application; Unit tests stay plain PHPUnit test cases.
pest()->extend(TestCase::class)->in('Feature');

// Domain and API tests need the schema; each test runs in a transaction that is rolled back.
pest()->use(RefreshDatabase::class)->in('Feature/Listings', 'Feature/Leads', 'Feature/Api', 'Feature/GraphQL', 'Feature/Knowledge', 'Feature/Agent', 'Feature/Events');

// The evals (docs/agent.md) boot the application and need the schema; they are a group of their own, so that
// `make test` skips them (phpunit.xml) and `make evals` runs only them.
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->group('evals')->in('Evals');

// No HNSW index scan in the transactions of these tests. A vector search over the few live rows of a test must be exact:
// the index is approximate, and the entries of rows that earlier tests rolled back stay in it until VACUUM, which can
// hide the live rows from a scan (an empty result, whatever hnsw.ef_search and hnsw.iterative_scan say). Whether the
// planner picks the index depends on statistics that autovacuum rewrites while the suite runs, so without this the
// failure is intermittent. SET LOCAL ends with the test's transaction. The index itself is tested on a table of its
// own in Feature/Shared/PgvectorFilteredSearchTest.php, which has no transaction and is not listed here.
pest()->beforeEach(function () {
    DB::statement('SET LOCAL enable_indexscan = off');
})->in('Feature/Listings', 'Feature/Leads', 'Feature/Api', 'Feature/GraphQL', 'Feature/Knowledge', 'Feature/Agent', 'Feature/Events', 'Evals');

// API tests check every response against the contract in openapi/openapi.yaml.
pest()->beforeEach(function () {
    config(['spectator.sources.local.base_path' => base_path('openapi')]);
    Spectator::using('openapi.yaml');
})->in('Feature/Api');
