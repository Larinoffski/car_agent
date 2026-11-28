<?php

use App\Modules\Listings\Embedding\EmbeddingBatchResult;
use App\Modules\Listings\Embedding\ListingEmbeddingText;
use App\Modules\Listings\Jobs\EmbedListings;
use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\FakeEmbedder;
use Illuminate\Support\Facades\DB;

/**
 * A real embedder wrapped to count calls. Texts containing EMPTYMARK get an all-zero vector,
 * which is what the fake embedder returns for a text without word tokens.
 */
class SpyEmbedder implements Embedder
{
    /** @var list<list<string>> */
    public array $calls = [];

    public function __construct(private readonly FakeEmbedder $inner, private readonly string $model = 'fake-hash-v1') {}

    public function embed(array $texts): array
    {
        $this->calls[] = $texts;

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
