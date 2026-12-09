<?php

use App\Shared\Embedding\FakeEmbedder;
use App\Shared\Events\LogEventBus;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Translation\GlossaryTranslator;
use App\Shared\VectorStore\PgvectorStore;
use Illuminate\Support\Facades\DB;

// `app:ready` covers what GET /up does not: /up answers 200 once the framework boots, without touching the database.

it('passes on a migrated database with the vector extension and resolvable drivers', function () {
    $this->artisan('app:ready')->expectsOutputToContain('Ready')->assertSuccessful();
});

it('fails while a migration is pending', function () {
    DB::beginTransaction();
    try {
        DB::table('migrations')->orderByDesc('id')->limit(1)->delete();

        $this->artisan('app:ready')->expectsOutputToContain('pending migration')->assertFailed();
    } finally {
        DB::rollBack();
    }
});

it('fails for a driver that does not resolve', function () {
    config(['llm.provider' => 'nonexistent']);

    $this->artisan('app:ready')->expectsOutputToContain('LlmClient')->assertFailed();
});

it('prints the resolved implementation of each swap point, the model client without its decorators', function () {
    $this->artisan('app:ready')
        ->expectsOutputToContain(PgvectorStore::class)
        ->expectsOutputToContain(FakeEmbedder::class)
        ->expectsOutputToContain(GlossaryTranslator::class)
        ->expectsOutputToContain(FakeLlmClient::class)
        ->expectsOutputToContain(LogEventBus::class)
        ->assertSuccessful();
});

it('prints the exception class, not its message, when a driver does not resolve', function () {
    config(['llm.provider' => 'secret-looking-typo']);

    $this->artisan('app:ready')->doesntExpectOutputToContain('secret-looking-typo')->expectsOutputToContain(InvalidArgumentException::class)->assertFailed();
});

it('fails in staging and production while a stand-in is bound, and lists each one', function (string $environment) {
    app()['env'] = $environment;

    $exit = Artisan::call('app:ready');

    expect($exit)->toBe(1)->and(Artisan::output())
        ->toContain('is a stand-in: '.FakeLlmClient::class)
        ->toContain('is a stand-in: '.FakeEmbedder::class)
        ->toContain('is a stand-in: '.GlossaryTranslator::class)
        ->toContain('is a stand-in: '.LogEventBus::class)
        ->not->toContain('Ready.');
})->with(['staging', 'production']);

it('passes in production with --allow-stand-ins and still says what is a stand-in', function () {
    app()['env'] = 'production';

    $this->artisan('app:ready', ['--allow-stand-ins' => true])->expectsOutputToContain('stand-in')->assertSuccessful();
});

it('does not fail on a stand-in outside staging and production', function () {
    app()['env'] = 'local';

    $this->artisan('app:ready')->expectsOutputToContain('Ready')->assertSuccessful();
});
