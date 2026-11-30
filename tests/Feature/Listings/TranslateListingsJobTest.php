<?php

use App\Modules\Listings\Jobs\EmbedListings;
use App\Modules\Listings\Jobs\TranslateListings;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Models\ListingTranslation;
use App\Modules\Listings\Translation\ListingTranslationText;
use App\Modules\Listings\Translation\TranslationBatchResult;
use App\Shared\Translation\GlossaryTranslator;
use App\Shared\Translation\Language;
use App\Shared\Translation\Translator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// spyEmbedder() and someListings() come from EmbedListingsJobTest.php.

/** The glossary translator wrapped to count calls and to carry any model string. */
class SpyTranslator implements Translator
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** Runs while translate() is "waiting for the provider": a place to change data under the job's feet. */
    public ?Closure $duringTranslate = null;

    public function __construct(private readonly GlossaryTranslator $inner, private readonly ?string $model = null) {}

    public function translate(array $texts, Language $from, Language $to): array
    {
        $this->calls[] = $texts;
        if ($this->duringTranslate !== null) {
            ($this->duringTranslate)();
        }

        return $this->inner->translate($texts, $from, $to);
    }

    public function model(Language $to): string
    {
        return $this->model !== null ? "{$this->model}-{$to->value}" : $this->inner->model($to);
    }

    public function translatedTexts(): int
    {
        return array_sum(array_map('count', $this->calls));
    }
}

function spyTranslator(?string $model = null): SpyTranslator
{
    $spy = new SpyTranslator(GlossaryTranslator::fromFiles(config()->array('translation.glossaries')), $model);
    app()->instance(Translator::class, $spy);

    return $spy;
}

/** Runs the job inline through the container, as a worker would. */
function runTranslate(array $ids, Language $language = Language::Fr, bool $force = false): TranslationBatchResult
{
    return app()->call([new TranslateListings($ids, $language, $force), 'handle']);
}

/** @return list<string> the data-changing statements run by $callback */
function translationWritesDuring(Closure $callback): array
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

it('translates listings and stores the text, the hash and model of its source, and the embedding', function () {
    $spy = spyTranslator();
    $embedder = spyEmbedder();
    $listing = Listing::factory()->create(['title' => '2019 Toyota Camry Sport', 'description' => 'Heated seats and a backup camera.']);

    $result = runTranslate([$listing->id]);

    $row = ListingTranslation::query()->where('listing_id', $listing->id)->firstOrFail();
    $texts = new ListingTranslationText;

    expect($result->translated)->toBe(1)->and($result->unchanged)->toBe(0)
        ->and($row->language)->toBe('fr')
        ->and($row->title)->toBe('2019 Toyota Camry Sport')
        ->and($row->description)->toBe('Sièges chauffants et une caméra de recul.')
        ->and($row->translator_model)->toBe($spy->model(Language::Fr))
        ->and($row->source_hash)->toBe($texts->sourceHash($spy->model(Language::Fr), $listing))
        ->and($row->embedding_model)->toBe('fake-hash-v1')
        ->and($row->embedding_hash)->toBe($texts->embeddingHash('fake-hash-v1', $listing, $row))
        ->and($row->embedded_at)->not->toBeNull()
        ->and($spy->calls)->toHaveCount(1)
        ->and($embedder->embeddedTexts())->toBe(1)
        ->and(DB::table('listing_translations')->whereNotNull('embedding')->count())->toBe(1);
});

it('does not translate, embed or write anything for current translations on a second run', function () {
    $spy = spyTranslator();
    $embedder = spyEmbedder();
    $ids = someListings(4);
    runTranslate($ids);
    $translateCalls = count($spy->calls);
    $embedCalls = count($embedder->calls);

    $result = null;
    $writes = translationWritesDuring(function () use ($ids, &$result) {
        $result = runTranslate($ids);
    });

    expect($result->translated)->toBe(0)->and($result->unchanged)->toBe(4)
        ->and(count($spy->calls))->toBe($translateCalls)
        ->and(count($embedder->calls))->toBe($embedCalls)
        ->and($writes)->toBe([]);
});

it('translates again only the listing whose source text changed', function () {
    $spy = spyTranslator();
    spyEmbedder();
    $ids = someListings(3);
    runTranslate($ids);
    $spy->calls = [];

    Listing::query()->whereKey($ids[1])->update(['description' => 'Heated seats only.']);
    $result = runTranslate($ids);

    expect($result->translated)->toBe(1)->and($result->unchanged)->toBe(2)
        ->and($spy->translatedTexts())->toBe(2) // the title and the description of one listing
        ->and(ListingTranslation::query()->where('listing_id', $ids[1])->value('description'))->toBe('Sièges chauffants only.');
});

it('translates everything again when the model string of the translator changes', function () {
    spyTranslator('translator-v1');
    spyEmbedder();
    $ids = someListings(3);
    runTranslate($ids);

    $newModel = spyTranslator('translator-v2');
    $result = runTranslate($ids);

    expect($result->translated)->toBe(3)
        ->and($newModel->translatedTexts())->toBe(6)
        ->and(ListingTranslation::query()->pluck('translator_model')->unique()->all())->toBe(['translator-v2-fr']);
});

it('translates unchanged listings again when forced', function () {
    $spy = spyTranslator();
    spyEmbedder();
    $ids = someListings(3);
    runTranslate($ids);
    $spy->calls = [];

    $result = runTranslate($ids, force: true);

    expect($result->translated)->toBe(3)->and($result->unchanged)->toBe(0)->and($spy->translatedTexts())->toBe(6);
});

it('embeds the translation again, without translating, when the embedder model changes', function () {
    $spy = spyTranslator();
    spyEmbedder('fake-hash-v1');
    $ids = someListings(3);
    runTranslate($ids);
    $spy->calls = [];

    $newEmbedder = spyEmbedder('fake-hash-v2');
    $result = runTranslate($ids);

    expect($result->translated)->toBe(0)->and($result->reembedded)->toBe(3)->and($result->unchanged)->toBe(0)
        ->and($spy->calls)->toBe([])
        ->and($newEmbedder->embeddedTexts())->toBe(3)
        ->and(ListingTranslation::query()->pluck('embedding_model')->unique()->all())->toBe(['fake-hash-v2']);
});

it('keeps a translation per language, each from its own glossary and run', function () {
    $spy = spyTranslator();
    spyEmbedder();
    $listing = Listing::factory()->create(['description' => 'Heated seats.']);

    runTranslate([$listing->id], Language::Fr);
    $french = ListingTranslation::query()->firstOrFail();
    $result = runTranslate([$listing->id], Language::Es);

    expect($result->translated)->toBe(1)
        ->and(ListingTranslation::query()->where('language', 'fr')->value('description'))->toBe('Sièges chauffants.')
        ->and(ListingTranslation::query()->where('language', 'es')->value('description'))->toBe('Asientos calefactados.')
        ->and(ListingTranslation::query()->where('language', 'fr')->value('updated_at')->equalTo($french->updated_at))->toBeTrue()
        ->and(ListingTranslation::query()->count())->toBe(2)
        ->and($spy->calls)->toHaveCount(2);
});

it('leaves the English row and its embedding untouched', function () {
    spyTranslator();
    spyEmbedder();
    $ids = someListings(2);
    app()->call([new EmbedListings($ids), 'handle']);
    $before = DB::table('listings')->selectRaw('id, title, description, embedding::text AS embedding, embedding_hash, embedded_at, updated_at')->orderBy('id')->get()->all();

    runTranslate($ids);

    expect(DB::table('listings')->selectRaw('id, title, description, embedding::text AS embedding, embedding_hash, embedded_at, updated_at')->orderBy('id')->get()->all())->toEqual($before);
});

it('refuses the source language and a language without a glossary', function (Language $language) {
    spyTranslator();
    spyEmbedder();

    runTranslate(someListings(1), $language);
})->with([Language::En])->throws(InvalidArgumentException::class, 'source language');

it('skips a listing that was edited while its translation was being made', function () {
    $spy = spyTranslator();
    spyEmbedder();
    $ids = someListings(2);
    $spy->duringTranslate = fn () => Listing::query()->whereKey($ids[0])->update(['description' => 'Edited meanwhile.']);

    $result = runTranslate($ids);

    expect($result->translated)->toBe(1)->and($result->skipped)->toBe(1)
        ->and(ListingTranslation::query()->where('listing_id', $ids[0])->exists())->toBeFalse();
});

it('counts a translation whose embedding is a zero vector as empty and stores no vector', function () {
    spyTranslator();
    $embedder = spyEmbedder();
    $listing = Listing::factory()->create(['title' => 'EMPTYMARK', 'description' => 'EMPTYMARK']);

    $result = runTranslate([$listing->id]);

    $row = ListingTranslation::query()->where('listing_id', $listing->id)->firstOrFail();
    expect($result->translated)->toBe(1)->and($result->empty)->toBe(1)
        ->and($row->embedding_hash)->toBe((new ListingTranslationText)->embeddingHash('fake-hash-v1', $listing, $row))
        ->and($row->embedding_model)->toBe('fake-hash-v1')
        ->and(DB::table('listing_translations')->whereNotNull('embedding')->count())->toBe(0)
        ->and($embedder->embeddedTexts())->toBe(1);
});

it('does not embed or write anything on a second run for a translation with a zero vector', function () {
    $spy = spyTranslator();
    $embedder = spyEmbedder();
    $listing = Listing::factory()->create(['title' => 'EMPTYMARK', 'description' => 'EMPTYMARK']);
    runTranslate([$listing->id]);
    $translateCalls = count($spy->calls);
    $embedCalls = count($embedder->calls);

    $result = null;
    $writes = translationWritesDuring(function () use ($listing, &$result) {
        $result = runTranslate([$listing->id]);
    });

    expect($result->unchanged)->toBe(1)->and($result->translated)->toBe(0)->and($result->empty)->toBe(0)
        ->and(count($spy->calls))->toBe($translateCalls)
        ->and(count($embedder->calls))->toBe($embedCalls)
        ->and($writes)->toBe([]);
});

it('updates the translation another worker committed meanwhile instead of inserting a duplicate', function () {
    spyTranslator();
    spyEmbedder();
    config(['database.connections.holder' => config('database.connections.'.config('database.default'))]);
    $holder = DB::connection('holder');

    // Committed through a second connection, as in EmbedListingsJobTest: the test's own transaction is invisible to it.
    $now = now()->toDateTimeString();
    $dealerId = $holder->table('dealers')->insertGetId(['name' => 'Race Test', 'city' => 'Ottawa', 'province' => 'ON', 'phone' => '1', 'email' => 'race@example.test', 'created_at' => $now, 'updated_at' => $now]);
    $id = $holder->table('listings')->insertGetId([
        'dealer_id' => $dealerId, 'make' => 'Race', 'model' => 'Test', 'year' => 2020, 'mileage_km' => 1, 'price_cents' => 1,
        'body_type' => 'sedan', 'transmission' => 'manual', 'fuel_type' => 'gasoline', 'title' => 'Race 1',
        'description' => 'Heated seats.', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);
    // A second worker commits its translation of the listing at the first query of the write transaction. Before the
    // listing is locked that succeeds, and the job must see the row; once the row is locked the insert of the other
    // worker waits for the lock (a foreign key check) and gives up here: either way, one row must be left.
    $holder->statement("SET lock_timeout = '300ms'");
    $fired = false;
    DB::listen(function () use (&$fired, $holder, $id, $now) {
        if ($fired || DB::transactionLevel() < 2) {
            return;
        }
        $fired = true;
        try {
            $holder->table('listing_translations')->insert([
                'listing_id' => $id, 'language' => 'fr', 'title' => 'Other worker', 'description' => 'Other worker',
                'source_hash' => str_repeat('0', 64), 'translator_model' => 'other', 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (QueryException) {
            // Lock timeout: the listing is already locked by the job.
        }
    });

    try {
        $result = runTranslate([$id]);

        expect($result->translated)->toBe(1)
            ->and(DB::table('listing_translations')->where('listing_id', $id)->count())->toBe(1)
            ->and(ListingTranslation::query()->where('listing_id', $id)->value('title'))->toBe('Race 1');
    } finally {
        DB::rollBack();
        DB::beginTransaction();
        $holder->table('listing_translations')->where('listing_id', $id)->delete();
        $holder->table('listings')->where('id', $id)->delete();
        $holder->table('dealers')->where('id', $dealerId)->delete();
    }
});

it('reads no vector column and loads the listings with a fixed number of queries', function () {
    spyTranslator();
    spyEmbedder();
    $ids = someListings(6);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    runTranslate($ids);

    $selects = array_filter($queries, fn (string $sql): bool => str_starts_with(ltrim($sql), 'select') && str_contains($sql, '"listing'));
    expect(count($selects))->toBeLessThan(6)
        ->and(array_filter($selects, fn (string $sql): bool => str_contains($sql, 'select *')))->toBe([]);
});
