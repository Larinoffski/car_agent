<?php

namespace App\Modules\Listings\Enums;

enum ListingSort: string
{
    case Newest = 'newest';
    case PriceAsc = 'price_asc';
    case PriceDesc = 'price_desc';
}
