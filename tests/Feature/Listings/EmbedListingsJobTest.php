<?php

use App\Modules\Listings\Embedding\EmbeddingBatchResult;
use App\Modules\Listings\Embedding\ListingEmbeddingText;
use App\Modules\Listings\Jobs\EmbedListings;
use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\FakeEmbedder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A real embedder wrapped to count calls. Texts containing EMPTYMARK get an all-zero vector,
 * which is what the fake embedder returns for a text without word tokens.
 */
class SpyEmbedder implements Embedder
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** Runs while embed() is "waiting for the provider": a place to change data under the job's feet. */
    public ?Closure $duringEmbed = null;

    public function __construct(private readonly FakeEmbedder $inner, private readonly string $model = 'fake-hash-v1') {}

    public function embed(array $texts): array
    {
        $this->calls[] = $texts;
        if ($this->duringEmbed !== null) {
            ($this->duringEmbed)();
        }

        return array_map(
            fn (string $text, array $vector): array => str_contains($text, 'EMPTYMARK') ? array_fill(0, $this->dimensions(), 0.0) : $vector,
            $texts,
            $this->inner->embed($texts),
        );
    }

    public function dimensions(): int
    {
        return $this->inner->dimensions();
    }

    public function model(): string
    {
        return $this->model;
    }

    public function embeddedTexts(): int
    {
        return array_sum(array_map('count', $this->calls));
    }
}

function spyEmbedder(string $model = 'fake-hash-v1'): SpyEmbedder
{
    $spy = new SpyEmbedder(new FakeEmbedder(config()->integer('embedding.dimensions')), $model);
    app()->instance(Embedder::class, $spy);

    return $spy;
}

/** @return list<int> */
function someListings(int $count): array
{
    return Listing::factory()->count($count)->create()->pluck('id')->all();
}

/** Runs the job inline through the container, as a worker would, and returns what handle() returns. */
function runEmbed(array $ids, bool $force = false): EmbeddingBatchResult
{
    return app()->call([new EmbedListings($ids, $force), 'handle']);
}

/** @return list<string> the data-changing statements run by $callback */
function writesDuring(Closure $callback): array
{
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(update|insert|delete)/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    $callback();

    return $writes;
}

it('embeds listings and stores the vector, model, hash and time', function () {
    $spy = spyEmbedder();
    $ids = someListings(3);

    $result = runEmbed($ids);

    $listing = Listing::query()->findOrFail($ids[0]);
    $builder = new ListingEmbeddingText;

    expect($result->embedded)->toBe(3)->and($result->unchanged)->toBe(0)->and($result->empty)->toBe(0)
        ->and($spy->calls)->toHaveCount(1)
        ->and($spy->calls[0])->toHaveCount(3)
        ->and($listing->embedding_model)->toBe('fake-hash-v1')
        ->and($listing->embedding_hash)->toBe($builder->hash('fake-hash-v1', $builder->text($listing)))
        ->and($listing->embedded_at)->not->toBeNull()
        ->and(DB::table('listings')->whereNotNull('embedding')->count())->toBe(3);
});

it('does not embed or write anything for unchanged listings on a second run', function () {
    $spy = spyEmbedder();
    $ids = someListings(4);
    runEmbed($ids);
    $callsAfterFirstRun = count($spy->calls);
    $stored = DB::table('listings')->orderBy('id')->pluck('embedded_at', 'id')->all();

    $result = null;
    $writes = writesDuring(function () use ($ids, &$result) {
        $result = runEmbed($ids);
    });

    expect($result->embedded)->toBe(0)->and($result->unchanged)->toBe(4)
        ->and(count($spy->calls))->toBe($callsAfterFirstRun)
        ->and($writes)->toBe([])
        ->and(DB::table('listings')->orderBy('id')->pluck('embedded_at', 'id')->all())->toBe($stored);
});

it('re-embeds only the listing whose text changed', function () {
    $spy = spyEmbedder();
    $ids = someListings(3);
    runEmbed($ids);
    $spy->calls = [];

    Listing::query()->whereKey($ids[1])->update(['description' => 'Completely new description.']);
    $result = runEmbed($ids);

    expect($result->embedded)->toBe(1)->and($result->unchanged)->toBe(2)
        ->and($spy->embeddedTexts())->toBe(1)
        ->and($spy->calls[0][0])->toContain('Completely new description.');
});

it('re-embeds everything when the model string changes', function () {
    spyEmbedder('fake-hash-v1');
    $ids = someListings(3);
    runEmbed($ids);

    $newModel = spyEmbedder('fake-hash-v2');
    $result = runEmbed($ids);

    expect($result->embedded)->toBe(3)
        ->and($newModel->embeddedTexts())->toBe(3)
        ->and(Listing::query()->pluck('embedding_model')->unique()->all())->toBe(['fake-hash-v2']);
});

it('re-embeds unchanged listings when forced', function () {
    $spy = spyEmbedder();
    $ids = someListings(3);
    runEmbed($ids);
    $spy->calls = [];

    $result = runEmbed($ids, force: true);

    expect($result->embedded)->toBe(3)->and($result->unchanged)->toBe(0)->and($spy->embeddedTexts())->toBe(3);
});

it('skips and reports a listing whose text yields a zero vector', function () {
    spyEmbedder();
    $ids = someListings(3);
    Listing::query()->whereKey($ids[1])->update(['description' => 'EMPTYMARK']);

    $result = runEmbed($ids);

    expect($result->embedded)->toBe(2)->and($result->empty)->toBe(1)->and($result->emptyIds)->toBe([$ids[1]])
        ->and(Listing::query()->findOrFail($ids[1])->embedding_hash)->toBeNull()
        ->and(DB::table('listings')->whereNotNull('embedding')->count())->toBe(2);
});

it('does not repeat work when two batches overlap', function () {
    $spy = spyEmbedder();
    $ids = someListings(8);

    $first = runEmbed(array_slice($ids, 0, 5));
    $second = runEmbed(array_slice($ids, 3));

    expect($first->embedded)->toBe(5)
        ->and($second->embedded)->toBe(3)->and($second->unchanged)->toBe(2)
        ->and($spy->embeddedTexts())->toBe(8);
});

it('is safe to run again after a failure part-way', function () {
    $spy = spyEmbedder();
    $ids = someListings(3);
    $embedder = new class($spy) implements Embedder
    {
        public function __construct(private readonly SpyEmbedder $inner) {}

        public function embed(array $texts): array
        {
            throw new RuntimeException('provider down');
        }

        public function dimensions(): int
        {
            return $this->inner->dimensions();
        }

        public function model(): string
        {
            return $this->inner->model();
        }
    };
    app()->instance(Embedder::class, $embedder);

    expect(fn () => runEmbed($ids))->toThrow(RuntimeException::class)
        ->and(DB::table('listings')->whereNotNull('embedding_hash')->count())->toBe(0);

    app()->instance(Embedder::class, $spy);

    expect(runEmbed($ids)->embedded)->toBe(3);
});

it('ignores ids that no longer exist', function () {
    spyEmbedder();
    $ids = someListings(2);

    $result = runEmbed([...$ids, 999999]);

    expect($result->embedded)->toBe(2);
});

it('fails loudly when the embedder returns a different number of vectors than texts', function () {
    $ids = someListings(3);
    $inner = spyEmbedder();
    app()->instance(Embedder::class, new class($inner) implements Embedder
    {
        public function __construct(private readonly SpyEmbedder $inner) {}

        public function embed(array $texts): array
        {
            return array_slice($this->inner->embed($texts), 1);
        }

        public function dimensions(): int
        {
            return $this->inner->dimensions();
        }

        public function model(): string
        {
            return $this->inner->model();
        }
    });

    expect(fn () => runEmbed($ids))->toThrow(UnexpectedValueException::class, '2 vectors for 3 texts')
        ->and(DB::table('listings')->whereNotNull('embedding')->count())->toBe(0);
});

it('does not hold a transaction or row locks while the embedder runs', function () {
    $spy = spyEmbedder();
    $ids = someListings(2);
    $levelDuringEmbed = null;
    $spy->duringEmbed = function () use (&$levelDuringEmbed) {
        // The test itself runs inside one transaction (RefreshDatabase), so that is the baseline level.
        $levelDuringEmbed = DB::transactionLevel();
    };
    $baseline = DB::transactionLevel();

    runEmbed($ids);

    expect($levelDuringEmbed)->toBe($baseline);
});

it('skips a listing that was edited while its text was being embedded, and picks it up next run', function () {
    $spy = spyEmbedder();
    $ids = someListings(3);
    $spy->duringEmbed = function () use ($ids) {
        Listing::query()->whereKey($ids[1])->update(['description' => 'Edited during the embed call.']);
    };

    $result = runEmbed($ids);

    expect($result->embedded)->toBe(2)->and($result->skipped)->toBe(1)
        ->and(Listing::query()->findOrFail($ids[1])->embedding_hash)->toBeNull();

    $spy->duringEmbed = null;
    $next = runEmbed($ids);

    expect($next->embedded)->toBe(1)->and($next->unchanged)->toBe(2)
        ->and(Listing::query()->findOrFail($ids[1])->embedding_hash)->not->toBeNull();
});

it('counts ids that no longer exist as skipped', function () {
    spyEmbedder();
    $ids = someListings(2);

    $result = runEmbed([...$ids, 999999]);

    expect($result->embedded)->toBe(2)->and($result->skipped)->toBe(1);
});

it('skips rows another connection holds locked and reports them', function () {
    $spy = spyEmbedder();
    config(['database.connections.holder' => config('database.connections.'.config('database.default'))]);
    $holder = DB::connection('holder');

    // The test's own data sits in an uncommitted transaction no other connection can see, so the rows that
    // get locked are committed through the second connection and removed again at the end.
    $now = now()->toDateTimeString();
    $dealerId = $holder->table('dealers')->insertGetId(['name' => 'Lock Test', 'city' => 'Ottawa', 'province' => 'ON', 'phone' => '1', 'email' => 'lock@example.test', 'created_at' => $now, 'updated_at' => $now]);
    $ids = [];
    foreach (range(1, 3) as $i) {
        $ids[] = $holder->table('listings')->insertGetId([
            'dealer_id' => $dealerId, 'make' => 'Lock', 'model' => 'Test', 'year' => 2020, 'mileage_km' => 1, 'price_cents' => 1,
            'body_type' => 'sedan', 'transmission' => 'manual', 'fuel_type' => 'gasoline', 'title' => "Lock {$i}",
            'description' => "lockrow{$i}", 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    try {
        $holder->beginTransaction();
        $holder->select('SELECT id FROM listings WHERE id = ? FOR UPDATE', [$ids[0]]);

        $result = runEmbed($ids);

        expect($result->embedded)->toBe(2)->and($result->skipped)->toBe(1)
            // The lock is only taken at write time, after the embed call, so the locked row was embedded too.
            ->and($spy->embeddedTexts())->toBe(3)
            ->and(Listing::query()->whereKey($ids[0])->value('embedding_hash'))->toBeNull();

        $holder->rollBack();

        expect(runEmbed($ids)->embedded)->toBe(1);
    } finally {
        if ($holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        // The job's writes hold row locks inside the test transaction; release them before deleting the rows.
        DB::rollBack();
        DB::beginTransaction();
        $holder->table('listings')->whereIn('id', $ids)->delete();
        $holder->table('dealers')->where('id', $dealerId)->delete();
    }
});

it('logs the counts of every run at info level', function () {
    spyEmbedder();
    $ids = someListings(3);
    Log::spy();

    runEmbed($ids);
    runEmbed($ids);

    Log::shouldHaveReceived('info')->twice();
    Log::shouldHaveReceived('info')->with('Listings embedded.', ['embedded' => 3, 'unchanged' => 0, 'empty' => 0, 'skipped' => 0])->once();
    Log::shouldHaveReceived('info')->with('Listings embedded.', ['embedded' => 0, 'unchanged' => 3, 'empty' => 0, 'skipped' => 0])->once();
});

it('has a timeout and a backoff', function () {
    $job = new EmbedListings([1]);

    expect($job->timeout)->toBeGreaterThan(0)->and($job->backoff())->not->toBeEmpty();
});
