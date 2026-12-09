<?php

use App\Modules\Agent\AgentServiceProvider;
use App\Modules\Knowledge\KnowledgeServiceProvider;
use App\Modules\Leads\LeadsServiceProvider;
use App\Modules\Listings\ListingsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Shared\SharedServiceProvider;

return [
    AppServiceProvider::class,
    SharedServiceProvider::class,
    ListingsServiceProvider::class,
    KnowledgeServiceProvider::class,
    AgentServiceProvider::class,
    LeadsServiceProvider::class,
];
