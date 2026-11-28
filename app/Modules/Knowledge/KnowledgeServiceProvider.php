<?php

namespace App\Modules\Knowledge;

use App\Modules\Knowledge\Chunking\Chunker;
use App\Modules\Knowledge\Console\IndexDocumentsCommand;
use App\Modules\Knowledge\Console\SeedDocumentsCommand;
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

        $this->commands([SeedDocumentsCommand::class, IndexDocumentsCommand::class]);
    }
}
