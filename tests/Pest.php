<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Feature tests boot the Laravel application; Unit tests stay plain PHPUnit test cases.
pest()->extend(TestCase::class)->in('Feature');

// Domain and API tests need the schema; each test runs in a transaction that is rolled back.
pest()->use(RefreshDatabase::class)->in('Feature/Listings', 'Feature/Leads');
