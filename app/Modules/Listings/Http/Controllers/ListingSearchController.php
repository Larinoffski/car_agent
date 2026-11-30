<?php

namespace App\Modules\Listings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Http\Requests\ListingSearchRequest;
use App\Modules\Listings\Http\Resources\ListingSearchHitResource;
use App\Modules\Listings\Search\ListingSearch;
use App\Modules\Listings\Search\ListingSearchRules;
use App\Shared\Translation\Language;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ListingSearchController extends Controller
{
    public function __invoke(ListingSearchRequest $request, ListingSearch $search): AnonymousResourceCollection
    {
        $filters = array_filter([
            'make' => $request->filled('make') ? $request->string('make')->toString() : null,
            'model' => $request->filled('model') ? $request->string('model')->toString() : null,
            'body_type' => $request->enum('body_type', BodyType::class)?->value,
            'transmission' => $request->enum('transmission', Transmission::class)?->value,
            'fuel_type' => $request->enum('fuel_type', FuelType::class)?->value,
            'dealer_id' => $request->filled('dealer_id') ? $request->integer('dealer_id') : null,
        ], static fn (string|int|null $value): bool => $value !== null);

        $mode = $request->enum('mode', SearchMode::class) ?? SearchMode::Hybrid;

        $language = $request->enum('lang', Language::class) ?? Language::En;

        $hits = $search->search(
            $mode,
            $request->string('q')->toString(),
            $request->filled('limit') ? $request->integer('limit') : ListingSearchRules::DEFAULT_LIMIT,
            $filters,
            $language,
        );

        return ListingSearchHitResource::collection($hits)->additional(['meta' => ['mode' => $mode->value, 'lang' => $language->value]]);
    }
}
