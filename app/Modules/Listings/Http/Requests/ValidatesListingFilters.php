<?php

namespace App\Modules\Listings\Http\Requests;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\Transmission;
use App\Shared\Http\RejectsUnsafeText;
use Illuminate\Validation\Rule;

/**
 * The equality filters that GET /api/v1/listings and GET /api/v1/listings/search share, and (through
 * RejectsUnsafeText) the text rule.
 * For a FormRequest.
 */
trait ValidatesListingFilters
{
    use RejectsUnsafeText;

    /** @return array<string, list<mixed>> */
    private function filterRules(): array
    {
        return [
            'make' => ['nullable', 'string', 'max:64'],
            'model' => ['nullable', 'string', 'max:64'],
            'body_type' => ['nullable', Rule::enum(BodyType::class)],
            'transmission' => ['nullable', Rule::enum(Transmission::class)],
            'fuel_type' => ['nullable', Rule::enum(FuelType::class)],
            'dealer_id' => ['nullable', 'integer', 'between:1,2147483647'],
        ];
    }
}
