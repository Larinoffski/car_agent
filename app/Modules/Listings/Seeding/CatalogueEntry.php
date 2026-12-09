<?php

namespace App\Modules\Listings\Seeding;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;

final readonly class CatalogueEntry
{
    /**
     * @param  non-empty-list<FuelType>  $fuels  Powertrains the model was sold with.
     * @param  bool  $manualAvailable  Whether a manual gearbox was offered (combustion models only).
     * @param  int  $msrpDollars  New price in dollars at the end of the year range.
     */
    public function __construct(
        public string $make,
        public string $model,
        public BodyType $body,
        public array $fuels,
        public bool $manualAvailable,
        public int $yearFrom,
        public int $yearTo,
        public int $msrpDollars,
    ) {}
}
