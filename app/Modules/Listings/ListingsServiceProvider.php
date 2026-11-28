<?php

namespace App\Modules\Listings;

use App\Modules\Listings\Console\EmbedListingsCommand;
use App\Modules\Listings\Console\SeedListingsCommand;
use App\Modules\Listings\Console\VectorBenchmarkCommand;
use App\Modules\Listings\Search\FullTextQuery;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class ListingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Not a singleton: the parser is read from config each time, and the class holds no state.
        $this->app->bind(FullTextQuery::class, fn (Application $app): FullTextQuery => new FullTextQuery(
            config()->string('search.fulltext.config'),
            config()->string('search.fulltext.parser'),
        ));

        $this->commands([SeedListingsCommand::class, EmbedListingsCommand::class, VectorBenchmarkCommand::class]);
    }
}
