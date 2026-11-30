<?php

namespace App\Modules\Listings;

use App\Modules\Listings\Console\EmbedListingsCommand;
use App\Modules\Listings\Console\ExplainListingsCommand;
use App\Modules\Listings\Console\RetrievalEvalCommand;
use App\Modules\Listings\Console\SeedListingsCommand;
use App\Modules\Listings\Console\TranslateListingsCommand;
use App\Modules\Listings\Console\VectorBenchmarkCommand;
use App\Modules\Listings\Search\FullTextQuery;
use App\Modules\Listings\Search\ListingFullTextSearch;
use App\Modules\Listings\Search\ListingHybridSearch;
use App\Modules\Listings\Search\ListingTranslationHitLoader;
use App\Modules\Listings\Search\ListingTranslationSearch;
use App\Shared\Embedding\QueryVector;
use App\Shared\Search\PostgresRankedSearch;
use App\Shared\Translation\Language;
use App\Shared\VectorStore\VectorStore;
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

        // The two searches over PostgreSQL share one configuration: the hybrid depth and constant come from
        // config/search.php and the vector store is the bound one.
        $this->app->when([ListingFullTextSearch::class, ListingHybridSearch::class])->needs(PostgresRankedSearch::class)->give(
            fn (Application $app): PostgresRankedSearch => new PostgresRankedSearch(
                $app->make('db.connection'),
                $app->make(VectorStore::class),
                $app->make(QueryVector::class),
                $app->make(FullTextQuery::class),
                config()->integer('search.hybrid.candidates'),
                config()->integer('search.hybrid.rrf_k'),
            ),
        );

        // The same ranked search for a language other than English, with that language's full-text configuration.
        $this->app->bind(ListingTranslationSearch::class, fn (Application $app): ListingTranslationSearch => new ListingTranslationSearch(
            fn (Language $language): PostgresRankedSearch => new PostgresRankedSearch(
                $app->make('db.connection'),
                $app->make(VectorStore::class),
                $app->make(QueryVector::class),
                new FullTextQuery($language->textSearchConfig(), config()->string('search.fulltext.parser')),
                config()->integer('search.hybrid.candidates'),
                config()->integer('search.hybrid.rrf_k'),
            ),
            $app->make(ListingTranslationHitLoader::class),
        ));

        $this->commands([SeedListingsCommand::class, EmbedListingsCommand::class, TranslateListingsCommand::class, VectorBenchmarkCommand::class, RetrievalEvalCommand::class, ExplainListingsCommand::class]);
    }
}
