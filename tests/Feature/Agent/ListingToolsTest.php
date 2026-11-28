<?php

use App\Modules\Agent\Tools\CompareListingsTool;
use App\Modules\Agent\Tools\GetListingTool;
use App\Modules\Agent\Tools\InputValidator;
use App\Modules\Agent\Tools\SearchListingsTool;
use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Models\Dealer;

require_once __DIR__.'/Helpers.php';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function camry(array $overrides = []): array
{
    return [
        'title' => '2019 Toyota Camry', 'make' => 'Toyota', 'model' => 'Camry', 'year' => 2019, 'mileage_km' => 60000,
        'price_cents' => 2500000, 'body_type' => BodyType::Sedan, 'transmission' => Transmission::Automatic,
        'fuel_type' => FuelType::Gasoline, 'description' => 'One careful owner, winter tyres included.',
        ...$overrides,
    ];
}

// search_listings

it('describes search_listings with a schema that validates its input', function () {
    $tool = app(SearchListingsTool::class);
    $validator = new InputValidator;

    expect($tool->name())->toBe('search_listings')
        ->and($tool->description())->not->toBe('')
        ->and($validator->errors($tool->inputSchema(), ['query' => 'family suv']))->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['query' => 'suv', 'make' => 'Toyota', 'body_type' => 'suv', 'transmission' => 'manual', 'fuel_type' => 'diesel', 'limit' => 10]))->toBe([])
        ->and($validator->errors($tool->inputSchema(), []))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['query' => 'suv', 'limit' => 11]))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['query' => 'suv', 'limit' => 0]))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['query' => 'suv', 'body_type' => 'spaceship']))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['query' => 'suv', 'status' => 'sold']))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['query' => '']))->not->toBe([]);
});

it('returns compact summaries of the hits with the dealer, wrapped titles and the ids as evidence', function () {
    $dealer = Dealer::factory()->create(['name' => 'Northside Motors', 'city' => 'Calgary']);
    $listing = agentListing(camry(['dealer_id' => $dealer->id]));

    $result = app(SearchListingsTool::class)->execute(['query' => 'toyota camry']);
    $data = decodeToolContent($result->content);

    expect($result->isError)->toBeFalse()
        ->and($result->listingIds)->toBe([$listing->id])
        ->and($data['results'])->toHaveCount(1);

    /** @var array{results: list<array<string, mixed>>} $data */
    $hit = $data['results'][0];
    $score = $hit['score'];
    unset($hit['score']);

    expect($hit)->toBe([
        'id' => $listing->id,
        'title' => '<untrusted_data>2019 Toyota Camry</untrusted_data>',
        'year' => 2019,
        'price_cents' => 2500000,
        'mileage_km' => 60000,
        'body_type' => 'sedan',
        'transmission' => 'automatic',
        'fuel_type' => 'gasoline',
        'dealer' => ['name' => '<untrusted_data>Northside Motors</untrusted_data>', 'city' => '<untrusted_data>Calgary</untrusted_data>'],
    ])
        // Hybrid mode: a Reciprocal Rank Fusion score with k = 60 is below 2 / 61; a ts_rank score is not bounded so.
        ->and($score)->toBeFloat()->toBeGreaterThan(0)->toBeLessThan(2 / 61 + 0.001);
});

it('applies the filters', function () {
    $toyota = agentListing(camry(['title' => '2019 Toyota Camry sedan']));
    $honda = agentListing(camry(['make' => 'Honda', 'model' => 'Accord', 'title' => '2019 Honda Accord sedan']));
    $diesel = agentListing(camry(['title' => '2019 Toyota Camry diesel sedan', 'fuel_type' => FuelType::Diesel]));

    $all = app(SearchListingsTool::class)->execute(['query' => 'sedan']);
    $byMake = app(SearchListingsTool::class)->execute(['query' => 'sedan', 'make' => 'Honda']);
    $byFuel = app(SearchListingsTool::class)->execute(['query' => 'sedan', 'fuel_type' => 'diesel']);

    expect($all->listingIds)->toContain($toyota->id, $honda->id, $diesel->id)
        ->and($byMake->listingIds)->toBe([$honda->id])
        ->and($byFuel->listingIds)->toBe([$diesel->id]);
});

it('returns at most the requested number of hits, five by default', function () {
    foreach (range(1, 12) as $i) {
        agentListing(camry(['title' => "Camry number {$i}"]));
    }

    $default = app(SearchListingsTool::class)->execute(['query' => 'camry']);
    $three = app(SearchListingsTool::class)->execute(['query' => 'camry', 'limit' => 3]);
    $max = app(SearchListingsTool::class)->execute(['query' => 'camry', 'limit' => 10]);

    expect($default->listingIds)->toHaveCount(5)
        ->and($three->listingIds)->toHaveCount(3)
        ->and($max->listingIds)->toHaveCount(10);
});

it('returns an empty list, not an error, when nothing matches', function () {
    agentListing(camry());

    $result = app(SearchListingsTool::class)->execute(['query' => 'camry', 'make' => 'Nonexistent']);

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('{"results":[]}')
        ->and($result->listingIds)->toBe([]);
});

it('does not run more queries for more hits', function () {
    foreach (range(1, 12) as $i) {
        agentListing(camry(['title' => "Camry number {$i}"]));
    }
    $tool = app(SearchListingsTool::class);

    $one = agentQueriesDuring(fn () => $tool->execute(['query' => 'camry', 'limit' => 1]));
    $ten = agentQueriesDuring(fn () => $tool->execute(['query' => 'camry', 'limit' => 10]));

    expect($ten)->toBe($one);
});

it('reports as seen only the hits that fit the byte cap', function () {
    foreach (range(1, 6) as $i) {
        agentListing(camry(['title' => "Camry number {$i}"]));
    }
    config(['agent.tools.max_result_bytes' => 900]);

    $result = app(SearchListingsTool::class)->execute(['query' => 'camry', 'limit' => 6]);
    $data = decodeToolContent($result->content);

    expect(strlen($result->content))->toBeLessThanOrEqual(900)
        ->and($data['truncated'])->toBeTrue()
        ->and($result->listingIds)->toBe(array_column((array) $data['results'], 'id'))
        ->and(count($result->listingIds))->toBeLessThan(6);
});

// get_listing

it('returns the whole listing with its description for get_listing', function () {
    $dealer = Dealer::factory()->create(['name' => 'Northside Motors', 'city' => 'Calgary', 'province' => 'AB']);
    $listing = agentListing(camry(['dealer_id' => $dealer->id]));

    $result = app(GetListingTool::class)->execute(['id' => $listing->id]);

    expect($result->isError)->toBeFalse()
        ->and($result->listingIds)->toBe([$listing->id])
        ->and(decodeToolContent($result->content))->toBe([
            'id' => $listing->id,
            'title' => '<untrusted_data>2019 Toyota Camry</untrusted_data>',
            'make' => '<untrusted_data>Toyota</untrusted_data>',
            'model' => '<untrusted_data>Camry</untrusted_data>',
            'year' => 2019,
            'mileage_km' => 60000,
            'price_cents' => 2500000,
            'body_type' => 'sedan',
            'transmission' => 'automatic',
            'fuel_type' => 'gasoline',
            'status' => 'active',
            'description' => '<untrusted_data>One careful owner, winter tyres included.</untrusted_data>',
            'dealer' => [
                'id' => $dealer->id,
                'name' => '<untrusted_data>Northside Motors</untrusted_data>',
                'city' => '<untrusted_data>Calgary</untrusted_data>',
                'province' => 'AB',
            ],
        ]);
});

it('cuts a long description to the field cap', function () {
    $listing = agentListing(camry(['description' => str_repeat('a', 5000)]));
    config(['agent.tools.max_field_chars' => 100]);

    $data = decodeToolContent(app(GetListingTool::class)->execute(['id' => $listing->id])->content);

    expect($data['description'])->toBe('<untrusted_data>'.str_repeat('a', 100).'…[truncated]</untrusted_data>');
});

it('answers an unknown listing id with an error result, not an exception', function () {
    $result = app(GetListingTool::class)->execute(['id' => 987654]);

    expect($result->isError)->toBeTrue()
        ->and(decodeToolContent($result->content)['error'])->toContain('987654')
        ->and($result->listingIds)->toBe([]);
});

it('validates the input of get_listing', function () {
    $schema = app(GetListingTool::class)->inputSchema();
    $validator = new InputValidator;

    expect($validator->errors($schema, ['id' => 5]))->toBe([])
        ->and($validator->errors($schema, ['id' => '5']))->not->toBe([])
        ->and($validator->errors($schema, ['id' => 0]))->not->toBe([])
        ->and($validator->errors($schema, []))->not->toBe([]);
});

// compare_listings

it('compares listings side by side with the computed differences', function () {
    $a = agentListing(camry(['year' => 2019, 'mileage_km' => 60000, 'price_cents' => 2500000]));
    $b = agentListing(camry(['title' => '2021 Honda Civic', 'make' => 'Honda', 'model' => 'Civic', 'year' => 2021, 'mileage_km' => 20000, 'price_cents' => 2900000, 'body_type' => BodyType::Hatchback]));

    $result = app(CompareListingsTool::class)->execute(['ids' => [$b->id, $a->id]]);
    $data = decodeToolContent($result->content);

    expect($result->isError)->toBeFalse()
        ->and($result->listingIds)->toBe([$b->id, $a->id])
        ->and(array_column((array) $data['listings'], 'id'))->toBe([$b->id, $a->id])
        ->and($data['differences'])->toBe([
            'price_cents' => ['lowest_id' => $a->id, 'highest_id' => $b->id, 'delta' => 400000],
            'mileage_km' => ['lowest_id' => $b->id, 'highest_id' => $a->id, 'delta' => 40000],
            'year' => ['lowest_id' => $a->id, 'highest_id' => $b->id, 'delta' => 2],
            'attributes_that_differ' => ['make', 'model', 'body_type'],
        ]);

    /** @var array{listings: list<array<string, mixed>>} $data */
    expect($data['listings'][0])->toBe([
        'id' => $b->id,
        'title' => '<untrusted_data>2021 Honda Civic</untrusted_data>',
        'make' => '<untrusted_data>Honda</untrusted_data>',
        'model' => '<untrusted_data>Civic</untrusted_data>',
        'year' => 2021,
        'mileage_km' => 20000,
        'price_cents' => 2900000,
        'body_type' => 'hatchback',
        'transmission' => 'automatic',
        'fuel_type' => 'gasoline',
        'dealer' => ['name' => '<untrusted_data>'.$b->dealer->name.'</untrusted_data>', 'city' => '<untrusted_data>'.$b->dealer->city.'</untrusted_data>'],
    ]);
});

it('compares up to four listings with a fixed number of queries', function () {
    $ids = array_map(fn (int $i): int => agentListing(camry(['year' => 2010 + $i]))->id, range(1, 4));
    $tool = app(CompareListingsTool::class);

    $two = agentQueriesDuring(fn () => $tool->execute(['ids' => array_slice($ids, 0, 2)]));
    $four = agentQueriesDuring(fn () => $tool->execute(['ids' => $ids]));

    expect($four)->toBe($two);
});

it('answers an error result naming every unknown id', function () {
    $a = agentListing(camry());

    $result = app(CompareListingsTool::class)->execute(['ids' => [$a->id, 777001, 777002]]);

    expect($result->isError)->toBeTrue()
        ->and(decodeToolContent($result->content)['error'])->toContain('777001')->toContain('777002')
        ->and($result->listingIds)->toBe([]);
});

it('requires two to four distinct ids for compare_listings', function () {
    $schema = app(CompareListingsTool::class)->inputSchema();
    $validator = new InputValidator;

    expect($validator->errors($schema, ['ids' => [1, 2]]))->toBe([])
        ->and($validator->errors($schema, ['ids' => [1, 2, 3, 4]]))->toBe([])
        ->and($validator->errors($schema, ['ids' => [1]]))->not->toBe([])
        ->and($validator->errors($schema, ['ids' => [1, 2, 3, 4, 5]]))->not->toBe([])
        ->and($validator->errors($schema, ['ids' => [1, 1]]))->not->toBe([])
        ->and($validator->errors($schema, ['ids' => ['a', 'b']]))->not->toBe([]);
});

// Output that does not fit the cap

/** Four listings whose every text is at its column maximum and made of characters that escaping inflates. */
function oversizedListingIds(): array
{
    return array_map(function (int $i): int {
        $dealer = Dealer::factory()->create(['name' => str_repeat('<', 255), 'city' => str_repeat('>', 255)]);

        return agentListing(camry([
            'dealer_id' => $dealer->id,
            'title' => str_repeat('<', 255),
            'make' => str_repeat('<', 64),
            'model' => str_repeat('>', 64),
            'description' => str_repeat('<', 8000),
            'year' => 2010 + $i,
        ]))->id;
    }, range(1, 4));
}

it('compares four listings with texts at the column maximum within the byte cap and marks the truncation', function () {
    $ids = oversizedListingIds();

    $result = app(CompareListingsTool::class)->execute(['ids' => $ids]);
    $data = decodeToolContent($result->content);

    expect($result->isError)->toBeFalse()
        ->and(strlen($result->content))->toBeLessThanOrEqual(config()->integer('agent.tools.max_result_bytes'))
        ->and($data['truncated'])->toBeTrue()
        ->and($result->listingIds)->toBe($ids);
});

it('returns get_listing within the byte cap for texts at the column maximum and marks the truncation', function () {
    $id = oversizedListingIds()[0];

    $result = app(GetListingTool::class)->execute(['id' => $id]);
    $data = decodeToolContent($result->content);

    expect($result->isError)->toBeFalse()
        ->and(strlen($result->content))->toBeLessThanOrEqual(config()->integer('agent.tools.max_result_bytes'))
        ->and($data['truncated'])->toBeTrue()
        ->and($result->listingIds)->toBe([$id]);
});

it('does not mark a get_listing result that fits as truncated', function () {
    $listing = agentListing(camry());

    $data = decodeToolContent(app(GetListingTool::class)->execute(['id' => $listing->id])->content);

    expect($data)->not->toHaveKey('truncated');
});
