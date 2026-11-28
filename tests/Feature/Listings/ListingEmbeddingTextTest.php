<?php

use App\Modules\Listings\Embedding\ListingEmbeddingText;
use App\Modules\Listings\Models\Listing;

function sampleListing(array $overrides = []): Listing
{
    return Listing::factory()->make([
        'title' => '2020 Toyota RAV4 XLE',
        'make' => 'Toyota',
        'model' => 'RAV4',
        'year' => 2020,
        'body_type' => 'suv',
        'transmission' => 'automatic',
        'fuel_type' => 'plug_in_hybrid',
        'description' => 'One owner, winter tires included.',
        ...$overrides,
    ]);
}

it('builds the text in a fixed order and format', function () {
    expect((new ListingEmbeddingText)->text(sampleListing()))->toBe(
        "2020 Toyota RAV4 XLE\nToyota RAV4 2020\nsuv automatic plug in hybrid\nOne owner, winter tires included."
    );
});

it('leaves out what the listing does not say about itself', function () {
    $text = (new ListingEmbeddingText)->text(sampleListing(['price_cents' => 123456789, 'mileage_km' => 987654]));

    expect($text)->not->toContain('123456789')->not->toContain('987654');
});

it('hashes the model string and the text with SHA-256', function () {
    $builder = new ListingEmbeddingText;

    expect($builder->hash('fake-hash-v1', 'some text'))->toBe(hash('sha256', "fake-hash-v1\nsome text"))
        ->and($builder->hash('fake-hash-v1', 'some text'))->toHaveLength(64);
});

it('changes the hash when the text changes', function () {
    $builder = new ListingEmbeddingText;
    $before = $builder->hash('m', $builder->text(sampleListing()));
    $after = $builder->hash('m', $builder->text(sampleListing(['description' => 'Rust-proofed.'])));

    expect($after)->not->toBe($before);
});

it('changes the hash when the model changes', function () {
    $builder = new ListingEmbeddingText;
    $text = $builder->text(sampleListing());

    expect($builder->hash('model-a', $text))->not->toBe($builder->hash('model-b', $text));
});
