<?php

namespace App\Modules\Leads;

use App\Modules\Leads\Console\CloseStaleLeadsCommand;
use App\Modules\Leads\Console\MarkListingSoldCommand;
use App\Modules\Leads\Console\NotifyDealerCommand;
use Illuminate\Support\ServiceProvider;

class LeadsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands([NotifyDealerCommand::class, MarkListingSoldCommand::class, CloseStaleLeadsCommand::class]);
    }
}
