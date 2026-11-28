<?php

namespace App\Modules\Listings\Enums;

enum ListingStatus: string
{
    case Active = 'active';
    case Sold = 'sold';
}
