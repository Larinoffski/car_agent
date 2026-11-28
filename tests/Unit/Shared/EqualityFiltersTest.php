<?php

use App\Shared\Search\EqualityFilters;

it('turns column => value pairs into AND conditions with bindings', function () {
    expect(EqualityFilters::sql(['make' => 'Toyota', 'd.dealer_id' => 7]))
        ->toBe([' AND make = ? AND d.dealer_id = ?', ['Toyota', 7]]);
});

it('gives no condition for no filters', function () {
    expect(EqualityFilters::sql([]))->toBe(['', []]);
});

it('rejects a key that is not a plain column name or table.column', function (string $key) {
    EqualityFilters::sql([$key => 1]);
})->with([
    'injection' => ['make = make OR 1=1 --'],
    'semicolon' => ['make; DROP TABLE listings'],
    'quote' => ['"make"'],
    'space' => ['a b'],
    'empty' => [''],
    'leading digit' => ['1make'],
    'three parts' => ['s.t.c'],
    'trailing dot' => ['t.'],
    'comment' => ['make--'],
])->throws(InvalidArgumentException::class, 'plain column');

it('accepts underscores, digits after the first character and one table qualifier', function () {
    expect(EqualityFilters::sql(['_a1' => 1, 'T_1.col_2' => 'x']))->toBe([' AND _a1 = ? AND T_1.col_2 = ?', [1, 'x']]);
});
