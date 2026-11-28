<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Listings\Models\Dealer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** @return list<array<mixed>> */
function documentSnapshot(): array
{
    return DB::table('dealer_documents')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
}

beforeEach(function () {
    Dealer::factory()->count(15)->create();
});

it('seeds at least thirty documents over the requested number of dealers', function () {
    $this->artisan('knowledge:seed', ['--dealers' => 12, '--seed' => 1])->assertSuccessful();

    expect(DealerDocument::query()->count())->toBeGreaterThanOrEqual(30)
        ->and(DealerDocument::query()->distinct()->count('dealer_id'))->toBe(12)
        ->and(DB::table('dealer_documents')->whereNotIn('dealer_id', DB::table('dealers')->select('id'))->count())->toBe(0);
});

it('gives each selected dealer a warranty, trade-in, financing and service document, and some a returns policy', function () {
    $this->artisan('knowledge:seed', ['--dealers' => 12, '--seed' => 1])->assertSuccessful();

    $topics = DealerDocument::query()->get()->groupBy('dealer_id')->map(fn ($documents) => $documents->map(fn (DealerDocument $d): string => $d->topic->value)->sort()->values()->all());

    expect($topics)->toHaveCount(12);
    foreach ($topics as $dealerTopics) {
        expect($dealerTopics)->toContain('warranty', 'trade_in', 'financing', 'service');
    }
    expect(DealerDocument::query()->where('topic', DocumentTopic::Returns)->count())->toBeGreaterThan(0)->toBeLessThan(12);
});

it('writes several paragraphs of 1500 to 4000 characters, named after the dealer', function () {
    $this->artisan('knowledge:seed', ['--dealers' => 12, '--seed' => 1])->assertSuccessful();

    foreach (DealerDocument::query()->with('dealer')->get() as $document) {
        $length = mb_strlen($document->body);

        expect($length)->toBeGreaterThanOrEqual(1500)->toBeLessThanOrEqual(4000)
            ->and(count(preg_split('/\n\n/', $document->body) ?: []))->toBeGreaterThanOrEqual(5)
            ->and($document->body)->toContain($document->dealer->name)
            ->and($document->title)->toContain($document->dealer->name);
    }
});

it('gives every document of a topic facts that no other document of that topic has', function () {
    $this->artisan('knowledge:seed', ['--dealers' => 12, '--seed' => 1])->assertSuccessful();

    // The first sentence that carries the main figures of each topic.
    $patterns = [
        'warranty' => '/covered for (\d+) months or ([\d,]+) km/',
        'trade_in' => '/trade-in bonus is \$([\d,]+) for vehicles up to (\d+) years old/',
        'financing' => '/from ([\d.]+)% to ([\d.]+)%/',
        'service' => '/Monday to Friday from ([\d:]+ [ap]m) to ([\d:]+ [ap]m)/',
        'returns' => '/(\d+) days and have driven less than ([\d,]+) km/',
    ];

    foreach ($patterns as $topic => $pattern) {
        $signatures = DealerDocument::query()->where('topic', $topic)->pluck('body')
            ->map(function (string $body) use ($pattern, $topic): string {
                expect(preg_match($pattern, $body, $m))->toBe(1, "no figures of the {$topic} pattern in a body");

                return implode('|', array_slice($m, 1));
            });

        expect($signatures->unique()->count())->toBe($signatures->count(), "{$topic} documents repeat their figures");
    }
});

it('gives the same documents for the same seed and replaces earlier documents with their chunks', function () {
    $this->artisan('knowledge:seed', ['--dealers' => 12, '--seed' => 7])->assertSuccessful();
    $first = documentSnapshot();
    DB::table('document_chunks')->insert(['document_id' => $first[0]['id'], 'position' => 0, 'content' => 'x', 'start_offset' => 0, 'end_offset' => 1]);

    $this->artisan('knowledge:seed', ['--dealers' => 12, '--seed' => 7])->assertSuccessful();

    expect(documentSnapshot())->toEqual($first)
        ->and(DB::table('document_chunks')->count())->toBe(0);

    $this->artisan('knowledge:seed', ['--dealers' => 12, '--seed' => 8])->assertSuccessful();

    expect(documentSnapshot())->not->toEqual($first);
});

it('does not depend on the clock', function () {
    $this->artisan('knowledge:seed', ['--dealers' => 5, '--seed' => 3])->assertSuccessful();
    $first = documentSnapshot();

    $this->travel(2)->days();
    $this->artisan('knowledge:seed', ['--dealers' => 5, '--seed' => 3])->assertSuccessful();

    expect(documentSnapshot())->toEqual($first);
});

it('rejects a dealer number outside 1 to 25 and more dealers than exist', function () {
    $this->artisan('knowledge:seed', ['--dealers' => 0])->assertFailed();
    $this->artisan('knowledge:seed', ['--dealers' => 26])->assertFailed();
    $this->artisan('knowledge:seed', ['--dealers' => 16])
        ->expectsOutputToContain('only 15 dealers')
        ->assertFailed();

    expect(DealerDocument::query()->count())->toBe(0);
});

it('refuses to delete documents outside local and testing without --force', function (string $environment) {
    $this->artisan('knowledge:seed', ['--dealers' => 3])->assertSuccessful();
    $before = documentSnapshot();
    app()->detectEnvironment(fn () => $environment);

    $this->artisan('knowledge:seed', ['--dealers' => 4])->assertFailed();

    expect(documentSnapshot())->toEqual($before);

    $this->artisan('knowledge:seed', ['--dealers' => 4, '--force' => true])->assertSuccessful();

    expect(DealerDocument::query()->distinct()->count('dealer_id'))->toBe(4);
})->with(['staging', 'production']);

it('says in its description that it deletes documents and chunks', function () {
    expect(Artisan::all()['knowledge:seed']->getDescription())->toContain('dealer documents and their chunks');
});
