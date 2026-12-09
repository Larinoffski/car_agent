<?php

namespace App\Modules\Knowledge;

use App\Modules\Knowledge\Chunking\Chunker;
use App\Modules\Knowledge\Console\IndexDocumentsCommand;
use App\Modules\Knowledge\Console\RetrievalEvalCommand;
use App\Modules\Knowledge\Console\SeedDocumentsCommand;
use App\Modules\Knowledge\Retrieval\Retriever;
use App\Shared\Embedding\QueryVector;
use App\Shared\Search\FullTextQuery;
use App\Shared\Search\PostgresRankedSearch;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class KnowledgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Not a singleton: the size and overlap are read from config on every resolution, and the class holds no state.
        $this->app->bind(Chunker::class, fn (): Chunker => new Chunker(
            config()->integer('knowledge.chunking.size'),
            config()->integer('knowledge.chunking.overlap'),
        ));

        // The ranked search of the retriever has its own depth, constant and full-text parser (config/knowledge.php);
        // the text search configuration must be the one the chunks' search_vector was generated with. Not a
        // singleton: config is read on every resolution, and nothing here holds per-request state.
        $this->app->when(Retriever::class)->needs(PostgresRankedSearch::class)->give(
            fn (Application $app): PostgresRankedSearch => new PostgresRankedSearch(
                $app->make('db.connection'),
                $app->make(VectorStore::class),
                $app->make(QueryVector::class),
                new FullTextQuery(config()->string('search.fulltext.config'), config()->string('knowledge.retrieval.parser')),
                config()->integer('knowledge.retrieval.candidates'),
                config()->integer('knowledge.retrieval.rrf_k'),
            ),
        );

        $this->commands([SeedDocumentsCommand::class, IndexDocumentsCommand::class, RetrievalEvalCommand::class]);
    }
}
