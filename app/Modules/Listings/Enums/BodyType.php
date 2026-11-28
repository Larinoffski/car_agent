<?php

namespace App\Modules\Listings\Enums;

enum BodyType: string
{
    case Sedan = 'sedan';
    case Suv = 'suv';
    case Hatchback = 'hatchback';
    case Coupe = 'coupe';
    case Convertible = 'convertible';
    case Wagon = 'wagon';
    case Pickup = 'pickup';
    case Minivan = 'minivan';
    case Van = 'van';
}
