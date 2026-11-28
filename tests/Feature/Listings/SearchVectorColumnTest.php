<?php

use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;

/** Ids of the listings whose search_vector matches a plain English tsquery. */
function textMatches(string $terms): array
{
    return array_map(
        fn (object $row): int => $row->id,
        DB::select("SELECT id FROM listings WHERE search_vector @@ plainto_tsquery('english', ?) ORDER BY id", [$terms]),
    );
}

it('fills search_vector when a listing is inserted', function () {
    $listing = Listing::factory()->create([
        'title' => '2019 Zephyr Quasar Sport', 'make' => 'Zephyr', 'model' => 'Quasar', 'description' => 'Runs on nebula power.',
    ]);

    expect(textMatches('quasar'))->toBe([$listing->id])
        ->and(textMatches('nebula'))->toBe([$listing->id])
        ->and(textMatches('sport'))->toBe([$listing->id]);
});

it('stems words with the configured text search configuration', function () {
    $listing = Listing::factory()->create(['description' => 'Heated seats and a towing hitch.']);

    expect(textMatches('tow'))->toBe([$listing->id])
        ->and(textMatches('seat'))->toBe([$listing->id]);
});

it('keeps search_vector current when the text columns are updated', function () {
    $listing = Listing::factory()->create(['title' => 'Plain', 'make' => 'Make', 'model' => 'Model', 'description' => 'oldword here']);

    $listing->update(['description' => 'newword here']);
    expect(textMatches('oldword'))->toBe([])
        ->and(textMatches('newword'))->toBe([$listing->id]);

    $listing->update(['title' => 'Retitled gizmo']);
    expect(textMatches('gizmo'))->toBe([$listing->id]);

    $listing->update(['model' => 'Widgetmodel']);
    expect(textMatches('widgetmodel'))->toBe([$listing->id]);
});

it('weights the title above the make and model, and those above the description', function () {
    Listing::factory()->create(['title' => 'Plain', 'make' => 'Make', 'model' => 'Model', 'description' => 'zephyr']);
    Listing::factory()->create(['title' => 'Plain', 'make' => 'Make', 'model' => 'zephyr', 'description' => 'text']);
    Listing::factory()->create(['title' => 'zephyr', 'make' => 'Make', 'model' => 'Model', 'description' => 'text']);

    $weights = collect(DB::select('SELECT search_vector::text AS v FROM listings ORDER BY id'))
        ->map(fn (object $row): string => preg_match("/'zephyr':\d+([A-D]?)/", $row->v, $m) === 1 ? ($m[1] ?: 'D') : '?')
        ->all();

    // ts_rank gives weights A to D in this order; a match in the description is weight C.
    expect($weights)->toBe(['C', 'B', 'A']);
});

it('is not recomputed into a different value by an embedding update', function () {
    $listing = Listing::factory()->create(['description' => 'zephyr']);
    $before = DB::scalar('SELECT search_vector::text FROM listings WHERE id = ?', [$listing->id]);

    DB::update('UPDATE listings SET embedding_model = ? WHERE id = ?', ['m', $listing->id]);

    expect(DB::scalar('SELECT search_vector::text FROM listings WHERE id = ?', [$listing->id]))->toBe($before);
});
