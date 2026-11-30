<?php

use App\Modules\Listings\Jobs\TranslateListings;
use App\Modules\Listings\Models\ListingTranslation;
use App\Shared\Translation\Language;
use Illuminate\Support\Facades\Queue;

// spyEmbedder() and someListings() come from EmbedListingsJobTest.php, spyTranslator() from TranslateListingsJobTest.php.

it('translates inline with --sync, French by default, and prints the counts', function () {
    spyTranslator();
    spyEmbedder();
    someListings(5);

    $this->artisan('listings:translate', ['--sync' => true])
        ->expectsOutputToContain('Translated 5, re-embedded 0, unchanged 0, empty 0, skipped 0.')
        ->expectsOutputToContain('Without a French translation: 0 of 5 listings.')
        ->assertSuccessful();

    expect(ListingTranslation::query()->where('language', 'fr')->count())->toBe(5);
});

it('translates into the language given', function () {
    spyTranslator();
    spyEmbedder();
    someListings(3);

    $this->artisan('listings:translate', ['--sync' => true, '--language' => 'es'])
        ->expectsOutputToContain('Translated 3, re-embedded 0, unchanged 0, empty 0, skipped 0.')
        ->expectsOutputToContain('Without a Spanish translation: 0 of 3 listings.')
        ->assertSuccessful();

    expect(ListingTranslation::query()->pluck('language')->unique()->all())->toBe(['es']);
});

it('translates nothing on a second run', function () {
    $spy = spyTranslator();
    spyEmbedder();
    someListings(5);
    $this->artisan('listings:translate', ['--sync' => true])->assertSuccessful();
    $spy->calls = [];

    $this->artisan('listings:translate', ['--sync' => true])
        ->expectsOutputToContain('Translated 0, re-embedded 0, unchanged 5, empty 0, skipped 0.')
        ->assertSuccessful();

    expect($spy->calls)->toBe([]);
});

it('translates everything again with --all', function () {
    $spy = spyTranslator();
    spyEmbedder();
    someListings(5);
    $this->artisan('listings:translate', ['--sync' => true])->assertSuccessful();
    $spy->calls = [];

    $this->artisan('listings:translate', ['--sync' => true, '--all' => true])
        ->expectsOutputToContain('Translated 5, re-embedded 0, unchanged 0, empty 0, skipped 0.')
        ->assertSuccessful();

    expect($spy->translatedTexts())->toBe(10);
});

it('walks listings in batches of the requested size', function () {
    $spy = spyTranslator();
    spyEmbedder();
    someListings(5);

    $this->artisan('listings:translate', ['--sync' => true, '--batch' => '2'])
        ->expectsOutputToContain('3 batches')
        ->assertSuccessful();

    expect(array_map('count', $spy->calls))->toBe([4, 4, 2]);
});

it('queues one job per batch without --sync', function () {
    Queue::fake();
    someListings(5);

    $this->artisan('listings:translate', ['--batch' => '2', '--language' => 'es'])
        ->expectsOutputToContain('Queued 3 batches')
        ->assertSuccessful();

    Queue::assertPushed(TranslateListings::class, 3);
    Queue::assertPushed(fn (TranslateListings $job): bool => $job->language === Language::Es && ! $job->force);
});

it('refuses the source language, an unknown language and a bad batch size', function (array $options) {
    $this->artisan('listings:translate', ['--sync' => true, ...$options])->assertFailed();
})->with([
    'source language' => [['--language' => 'en']],
    'unknown language' => [['--language' => 'de']],
    'zero batch' => [['--batch' => '0']],
    'text batch' => [['--batch' => 'many']],
]);
