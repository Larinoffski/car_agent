<?php

use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// runEmbed() comes from EmbedListingsJobTest.php.

function indexDefinition(): string
{
    return DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'listings_embedding_hnsw'")->indexdef;
}

it('prints the recall, latency, build and filtered tables and restores the default index', function () {
    $ids = Listing::factory()->count(60)->create()->pluck('id')->all();
    runEmbed($ids);
    $before = indexDefinition();

    expect(Artisan::call('listings:vector-benchmark', ['--queries' => 6]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('recall@10')->toContain('ef_search')->toContain('## Index build')
        ->toContain('## Filtered search')->toContain('strict_order')->toContain('(default)')
        ->and(indexDefinition())->toBe($before);
});

it('refuses to run when there are no embedded listings', function () {
    Listing::factory()->count(3)->create();

    $this->artisan('listings:vector-benchmark', ['--queries' => 2])->assertFailed();
});

it('refuses a query count below 1', function () {
    $this->artisan('listings:vector-benchmark', ['--queries' => 0])->assertFailed();
});

it('refuses to run outside local and testing without --force', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('listings:vector-benchmark', ['--queries' => 2])->assertFailed();
});
