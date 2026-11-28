<?php

namespace App\Modules\Listings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\ListingSort;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Http\Requests\ListingIndexRequest;
use App\Modules\Listings\Http\Resources\ListingResource;
use App\Modules\Listings\Models\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ListingController extends Controller
{
    public function index(ListingIndexRequest $request): AnonymousResourceCollection
    {
        $query = Listing::query()
            ->withoutEmbedding()
            ->with('dealer')
            ->where('status', ListingStatus::Active)
            ->when($request->filled('make'), fn (Builder $q) => $q->where('make', $request->string('make')->toString()))
            ->when($request->filled('model'), fn (Builder $q) => $q->where('model', $request->string('model')->toString()))
            ->when($request->filled('year_min'), fn (Builder $q) => $q->where('year', '>=', $request->integer('year_min')))
            ->when($request->filled('year_max'), fn (Builder $q) => $q->where('year', '<=', $request->integer('year_max')))
            ->when($request->filled('price_min'), fn (Builder $q) => $q->where('price_cents', '>=', $request->integer('price_min')))
            ->when($request->filled('price_max'), fn (Builder $q) => $q->where('price_cents', '<=', $request->integer('price_max')))
            ->when($request->filled('mileage_max'), fn (Builder $q) => $q->where('mileage_km', '<=', $request->integer('mileage_max')))
            ->when($request->filled('body_type'), fn (Builder $q) => $q->where('body_type', $request->enum('body_type', BodyType::class)))
            ->when($request->filled('transmission'), fn (Builder $q) => $q->where('transmission', $request->enum('transmission', Transmission::class)))
            ->when($request->filled('fuel_type'), fn (Builder $q) => $q->where('fuel_type', $request->enum('fuel_type', FuelType::class)))
            ->when($request->filled('dealer_id'), fn (Builder $q) => $q->where('dealer_id', $request->integer('dealer_id')));

        // id is the last sort key everywhere: it makes the cursor position unique when rows tie.
        match ($request->enum('sort', ListingSort::class) ?? ListingSort::Newest) {
            ListingSort::Newest => $query->orderByDesc('created_at')->orderByDesc('id'),
            ListingSort::PriceAsc => $query->orderBy('price_cents')->orderBy('id'),
            ListingSort::PriceDesc => $query->orderByDesc('price_cents')->orderByDesc('id'),
        };

        $perPage = $request->filled('per_page') ? $request->integer('per_page') : 20;

        return ListingResource::collection($query->cursorPaginate($perPage)->withQueryString());
    }

    public function show(int $id): ListingResource
    {
        $listing = Listing::query()->withoutEmbedding()->with('dealer')->find($id);

        abort_if($listing === null, 404, 'Listing not found.');

        return ListingResource::make($listing);
    }
}
