<?php

use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Seeding\Catalogue;
use App\Modules\Listings\Seeding\ListingGenerator;

function generated(int $seed, int $count = 300, int $dealers = 5): array
{
    return iterator_to_array((new ListingGenerator($seed))->listings($count, $dealers), false);
}

it('produces the same data for the same seed and different data for another', function () {
    expect(generated(1))->toBe(generated(1))
        ->and(generated(1))->not->toBe(generated(2))
        ->and(iterator_to_array((new ListingGenerator(7))->dealers(10), false))
        ->toBe(iterator_to_array((new ListingGenerator(7))->dealers(10), false));
});

it('generates only plausible make and model pairs with consistent attributes', function () {
    foreach (generated(3) as $row) {
        $entry = Catalogue::find($row['make'], $row['model']);

        expect($entry)->not->toBeNull()
            ->and($row['body_type'])->toBe($entry->body->value)
            ->and(in_array(FuelType::from($row['fuel_type']), $entry->fuels, true))->toBeTrue()
            ->and($row['year'])->toBeBetween($entry->yearFrom, $entry->yearTo)
            ->and($row['price_cents'])->toBeInt()->toBeGreaterThan(0)
            ->and($row['mileage_km'])->toBeInt()->toBeGreaterThanOrEqual(0)
            ->and($row['title'])->toStartWith($row['year'].' '.$row['make'].' '.$row['model'])
            ->and($row['dealer_id'])->toBeBetween(1, 5);

        if ($row['fuel_type'] === 'electric') {
            expect($row['transmission'])->toBe('automatic');
        }
    }
});

it('writes descriptions of two to five sentences built from the listing attributes', function () {
    foreach (generated(4) as $row) {
        $sentences = preg_match_all('/[.!](?: |$)/', $row['description']);

        expect($sentences)->toBeBetween(2, 5)
            ->and($row['description'])->toContain($row['make'].' '.$row['model'])
            ->and($row['description'])->toContain(number_format($row['mileage_km']).' km');
    }
});

it('uses a varied vocabulary across listings', function () {
    $rows = generated(5, 600);
    $descriptions = array_column($rows, 'description');
    $all = strtolower(implode(' ', $descriptions));

    expect(count(array_unique($descriptions)))->toBeGreaterThan(590);

    foreach (['family', 'commut', 'city driving', 'towing', 'off-road', 'fuel economy', 'winter', 'service history', 'accident-free', 'one owner'] as $phrase) {
        expect($all)->toContain($phrase);
    }
});

it('produces dealers with a two-letter province and unique emails', function () {
    $dealers = iterator_to_array((new ListingGenerator(1))->dealers(200), false);

    expect($dealers)->toHaveCount(200)
        ->and(array_unique(array_column($dealers, 'email')))->toHaveCount(200);

    foreach ($dealers as $dealer) {
        expect($dealer['province'])->toMatch('/^[A-Z]{2}$/')
            ->and($dealer['phone'])->toMatch('/^\+1 \d{3} 555 01\d\d$/');
    }
});
