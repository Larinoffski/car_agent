<?php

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
