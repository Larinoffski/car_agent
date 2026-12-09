<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Enums\Transmission;
use App\Shared\Translation\Language;
use Illuminate\Validation\Rule;

/**
 * What a search request may contain, for every way in: the REST endpoints (FormRequests) and the GraphQL query. The
 * keys are the names of the REST query string.
 */
final class ListingSearchRules
{
    /** The limit when the client sends none. */
    public const int DEFAULT_LIMIT = 10;

    /** Fields of free text, which must also pass App\Shared\Http\UnsafeText. */
    public const array TEXT_FIELDS = ['q', 'make', 'model'];

    /** @return array<string, list<mixed>> */
    public static function search(): array
    {
        return [
            'q' => ['required', 'string', 'min:1', 'max:200'],
            'mode' => ['nullable', Rule::enum(SearchMode::class)],
            'lang' => ['nullable', Rule::enum(Language::class)],
            'limit' => ['nullable', 'integer', 'between:1,'.ListingSearch::MAX_LIMIT],
            ...self::filters(),
        ];
    }

    /** @return array<string, list<mixed>> The equality filters that the listing list and both searches share. */
    public static function filters(): array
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
