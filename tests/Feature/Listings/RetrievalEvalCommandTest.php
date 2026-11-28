<?php

use App\Modules\Listings\Models\Listing;

// runEmbed() comes from EmbedListingsJobTest.php.

/** Writes a golden set file and returns its path. */
function evalFile(array $queries): string
{
    $path = tempnam(sys_get_temp_dir(), 'golden');
    file_put_contents($path, json_encode(['queries' => $queries], JSON_THROW_ON_ERROR));

    return $path;
}

function evalQuery(string $id, string $class, string $query, array $relevant, array $filters = []): array
{
    return ['id' => $id, 'class' => $class, 'query' => $query, 'filters' => $filters, 'relevant' => $relevant];
}

it('prints the metrics per mode and class, and scores a perfect answer 1', function () {
    $listing = Listing::factory()->create(['title' => 'Car', 'make' => 'Zephyr', 'model' => 'Quasar', 'description' => 'zephyr quasar', 'status' => 'active']);
    Listing::factory()->create(['title' => 'Car', 'make' => 'Other', 'model' => 'Model', 'description' => 'nothing here']);
    runEmbed([$listing->id]);

    $path = evalFile([evalQuery('kw-zephyr', 'keyword', 'zephyr quasar', [['column' => 'make', 'in' => ['Zephyr']]])]);

    $this->artisan('listings:retrieval-eval', ['--file' => $path, '--no-latency' => true])
        ->expectsOutputToContain('| fulltext | keyword | 1 | 0 | 1.000 | 1.000 | 1.000 |')
        ->expectsOutputToContain('| vector | keyword | 1 | 0 | 1.000 | 1.000 | 1.000 |')
        ->expectsOutputToContain('| hybrid | all | 1 | 0 | 1.000 | 1.000 | 1.000 |')
        ->assertSuccessful();
});

it('applies the settings given for one run', function () {
    $listing = Listing::factory()->create(['description' => 'zephyr']);
    runEmbed([$listing->id]);
    $path = evalFile([evalQuery('kw-zephyr', 'keyword', 'zephyr', [['description_contains' => 'zephyr']])]);

    $this->artisan('listings:retrieval-eval', ['--file' => $path, '--no-latency' => true, '--parser' => 'or', '--rrf-k' => '7', '--candidates' => '9'])
        ->expectsOutputToContain('full-text parser or, RRF k 7, candidates 9')
        ->assertSuccessful();
});

it('fails when a query has no relevant listing in the database', function () {
    Listing::factory()->create();
    $path = evalFile([evalQuery('kw-none', 'keyword', 'zephyr', [['column' => 'make', 'in' => ['Nonexistent']]])]);

    $this->artisan('listings:retrieval-eval', ['--file' => $path])
        ->expectsOutputToContain('kw-none')
        ->assertFailed();
});

it('fails on a malformed golden set, an unknown mode and a bad number', function (array $options) {
    $path = evalFile([evalQuery('kw-ok', 'keyword', 'zephyr', [['column' => 'make', 'in' => ['Toyota']]])]);

    $this->artisan('listings:retrieval-eval', ['--file' => $path, ...$options])->assertFailed();
})->with([
    'unknown mode' => [['--modes' => 'semantic']],
    'bad k' => [['--rrf-k' => '0']],
    'bad candidates' => [['--candidates' => 'many']],
    'missing file' => [['--file' => '/nonexistent.json']],
]);
