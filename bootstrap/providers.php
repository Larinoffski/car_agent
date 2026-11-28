<?php

use App\Modules\Listings\ListingsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Shared\SharedServiceProvider;

return [
    AppServiceProvider::class,
    SharedServiceProvider::class,
    ListingsServiceProvider::class,
];
