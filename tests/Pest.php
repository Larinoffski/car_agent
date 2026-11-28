<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Spectator\Spectator;
use Tests\TestCase;

// Feature tests boot the Laravel application; Unit tests stay plain PHPUnit test cases.
pest()->extend(TestCase::class)->in('Feature');

// Domain and API tests need the schema; each test runs in a transaction that is rolled back.
pest()->use(RefreshDatabase::class)->in('Feature/Listings', 'Feature/Leads', 'Feature/Api', 'Feature/Knowledge', 'Feature/Agent');

// API tests check every response against the contract in openapi/openapi.yaml.
pest()->beforeEach(function () {
    config(['spectator.sources.local.base_path' => base_path('openapi')]);
    Spectator::using('openapi.yaml');
})->in('Feature/Api');
