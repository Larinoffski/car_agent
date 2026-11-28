<?php

namespace App\Modules\Knowledge;

use App\Modules\Knowledge\Console\SeedDocumentsCommand;
use Illuminate\Support\ServiceProvider;

class KnowledgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([SeedDocumentsCommand::class]);
    }
}
