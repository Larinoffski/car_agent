<?php

use App\Shared\Translation\Language;

// translatedListing() comes from TranslatedSearchTest.php.

it('searches English and says so in meta.lang when lang is not given', function () {
    $listing = translatedListing('Heated seats and a backup camera.');

    $response = $this->getJson('/api/v1/listings/search?q=backup+camera')->assertOk()->assertValidResponse(200);

    expect($response->json('meta'))->toBe(['mode' => 'hybrid', 'lang' => 'en'])
        ->and($response->json('data.0.id'))->toBe($listing->id)
        ->and($response->json('data.0'))->not->toHaveKey('translation');
});

it('searches the translations with lang, and returns the translated text next to the original', function (Language $language, string $query, string $title, string $description) {
    $listing = translatedListing('Heated seats and a backup camera.', ['title' => '2019 Toyota Camry Limited']);

    $response = $this->getJson('/api/v1/listings/search?'.http_build_query(['q' => $query, 'lang' => $language->value]))
        ->assertOk()
        ->assertValidResponse(200);

    expect($response->json('meta.lang'))->toBe($language->value)
        ->and($response->json('data.0.id'))->toBe($listing->id)
        ->and($response->json('data.0.title'))->toBe('2019 Toyota Camry Limited')
        ->and($response->json('data.0.description'))->toBe('Heated seats and a backup camera.')
        ->and($response->json('data.0.translation'))->toBe(['language' => $language->value, 'title' => $title, 'description' => $description]);
})->with([
    'French' => [Language::Fr, 'caméra de recul', '2019 Toyota Camry Limitée', 'Sièges chauffants et une caméra de recul.'],
    'Spanish' => [Language::Es, 'cámara de reversa', '2019 Toyota Camry Limitada', 'Asientos calefactados y una cámara de reversa.'],
]);

it('finds nothing when the French words are searched in English', function () {
    translatedListing('Heated seats and a backup camera.');

    $response = $this->getJson('/api/v1/listings/search?'.http_build_query(['q' => 'caméra de recul', 'mode' => 'fulltext', 'lang' => 'en']))
        ->assertOk()->assertValidResponse(200);

    expect($response->json('data'))->toBe([]);
});

it('applies the filters in a translated search', function () {
    $toyota = translatedListing('Heated seats.', ['make' => 'Toyota']);
    translatedListing('Heated seats.', ['make' => 'Honda']);

    $response = $this->getJson('/api/v1/listings/search?'.http_build_query(['q' => 'sièges chauffants', 'lang' => 'fr', 'make' => 'Toyota']))
        ->assertOk()->assertValidResponse(200);

    expect(array_column($response->json('data'), 'id'))->toBe([$toyota->id]);
});

it('rejects a language that is not supported', function (string $lang) {
    $this->getJson('/api/v1/listings/search?'.http_build_query(['q' => 'camry', 'lang' => $lang]))
        ->assertStatus(422)
        ->assertValidResponse(422)
        ->assertJsonValidationErrors(['lang']);
})->with(['de', 'FR', 'english']);
