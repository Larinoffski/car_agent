<?php

namespace App\Modules\Listings;

use App\Modules\Listings\Console\EmbedListingsCommand;
use App\Modules\Listings\Console\RetrievalEvalCommand;
use App\Modules\Listings\Console\SeedListingsCommand;
use App\Modules\Listings\Console\VectorBenchmarkCommand;
use App\Modules\Listings\Search\FullTextQuery;
use App\Modules\Listings\Search\ListingHitLoader;
use App\Modules\Listings\Search\ListingHybridSearch;
use App\Modules\Listings\Search\ListingQueryVector;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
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

        $this->app->bind(ListingHybridSearch::class, fn (Application $app): ListingHybridSearch => new ListingHybridSearch(
            $app->make(ConnectionInterface::class),
            $app->make(VectorStore::class),
            $app->make(ListingQueryVector::class),
            $app->make(FullTextQuery::class),
            $app->make(ListingHitLoader::class),
            config()->integer('search.hybrid.candidates'),
            config()->integer('search.hybrid.rrf_k'),
        ));

        $this->commands([SeedListingsCommand::class, EmbedListingsCommand::class, VectorBenchmarkCommand::class, RetrievalEvalCommand::class]);
    }
}
