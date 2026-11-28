<?php

use App\Modules\Listings\Jobs\EmbedListings;
use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\Embedder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

// spyEmbedder() and someListings() come from EmbedListingsJobTest.php.

it('embeds inline with --sync and prints the counts', function () {
    spyEmbedder();
    someListings(5);

    $this->artisan('listings:embed', ['--sync' => true])
        ->expectsOutputToContain('Embedded 5, unchanged 0, empty 0, skipped 0.')
        ->assertSuccessful();

    expect(DB::table('listings')->whereNotNull('embedding')->count())->toBe(5);
});

it('embeds nothing on a second run', function () {
    $spy = spyEmbedder();
    someListings(5);
    $this->artisan('listings:embed', ['--sync' => true])->assertSuccessful();
    $spy->calls = [];

    $this->artisan('listings:embed', ['--sync' => true])
        ->expectsOutputToContain('Embedded 0, unchanged 5, empty 0, skipped 0.')
        ->assertSuccessful();

    expect($spy->calls)->toBe([]);
});

it('re-embeds everything with --all', function () {
    $spy = spyEmbedder();
    someListings(5);
    $this->artisan('listings:embed', ['--sync' => true])->assertSuccessful();
    $spy->calls = [];

    $this->artisan('listings:embed', ['--sync' => true, '--all' => true])
        ->expectsOutputToContain('Embedded 5, unchanged 0, empty 0, skipped 0.')
        ->assertSuccessful();

    expect($spy->embeddedTexts())->toBe(5);
});

it('counts listings skipped as empty', function () {
    spyEmbedder();
    $ids = someListings(3);
    Listing::query()->whereKey($ids[0])->update(['description' => 'EMPTYMARK']);

    $this->artisan('listings:embed', ['--sync' => true])
        ->expectsOutputToContain('Embedded 2, unchanged 0, empty 1, skipped 0.')
        ->assertSuccessful();
});

it('walks listings in id order in batches of the requested size', function () {
    $spy = spyEmbedder();
    $ids = someListings(5);

    $this->artisan('listings:embed', ['--sync' => true, '--batch' => 2])->assertSuccessful();

    expect(array_map('count', $spy->calls))->toBe([2, 2, 1]);
});

it('queues one job per batch, in id order, without embedding', function () {
    Queue::fake();
    $spy = spyEmbedder();
    $ids = someListings(5);

    $this->artisan('listings:embed', ['--batch' => 2, '--all' => true])
        ->expectsOutputToContain('Queued 3 batches')
        ->assertSuccessful();

    Queue::assertPushed(EmbedListings::class, 3);
    Queue::assertPushed(EmbedListings::class, fn (EmbedListings $job) => $job->ids === [$ids[0], $ids[1]] && $job->force === true);
    Queue::assertPushed(EmbedListings::class, fn (EmbedListings $job) => $job->ids === [$ids[4]]);
    expect($spy->calls)->toBe([]);
});

it('rejects a batch size outside the allowed range', function (string $batch) {
    $this->artisan('listings:embed', ['--batch' => $batch])->assertFailed();
})->with(['zero' => '0', 'negative' => '-1', 'text' => 'many', 'too large' => '5001']);

it('prints skipped listings with a hint to run again', function () {
    spyEmbedder();
    $ids = someListings(2);
    Listing::query()->whereKey($ids[0])->delete();
    // A skipped listing needs a lock held elsewhere or an edit mid-run; both are covered by the job tests.
    // Here the command's own output for a non-zero count is checked through a deleted-between-read-and-write row.
    $spy = app(Embedder::class);
    $spy->duringEmbed = fn () => Listing::query()->whereKey($ids[1])->update(['description' => 'edited mid run']);

    $this->artisan('listings:embed', ['--sync' => true])
        ->expectsOutputToContain('skipped 1')
        ->expectsOutputToContain('Run the command again')
        ->assertSuccessful();
});
