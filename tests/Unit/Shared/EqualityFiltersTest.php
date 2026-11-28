<?php

use App\Shared\Search\EqualityFilters;

it('turns column => value pairs into AND conditions with bindings', function () {
    expect(EqualityFilters::sql(['make' => 'Toyota', 'd.dealer_id' => 7]))
        ->toBe([' AND make = ? AND d.dealer_id = ?', ['Toyota', 7]]);
});

it('gives no condition for no filters', function () {
    expect(EqualityFilters::sql([]))->toBe(['', []]);
});
