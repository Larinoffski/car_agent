<?php

namespace App\Modules\Listings;

use App\Modules\Listings\Console\EmbedListingsCommand;
use App\Modules\Listings\Console\SeedListingsCommand;
use Illuminate\Support\ServiceProvider;

class ListingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([SeedListingsCommand::class, EmbedListingsCommand::class]);
    }
}
