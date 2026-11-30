<?php

namespace App\Modules\Leads;

use App\Modules\Leads\Console\NotifyDealerCommand;
use Illuminate\Support\ServiceProvider;

class LeadsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands([NotifyDealerCommand::class]);
    }
}
