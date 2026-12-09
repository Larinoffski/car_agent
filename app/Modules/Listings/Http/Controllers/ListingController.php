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
use Illuminate\Pagination\Cursor;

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
        $sort = $request->enum('sort', ListingSort::class) ?? ListingSort::Newest;
        match ($sort) {
            ListingSort::Newest => $query->orderByDesc('created_at')->orderByDesc('id'),
            ListingSort::PriceAsc => $query->orderBy('price_cents')->orderBy('id'),
            ListingSort::PriceDesc => $query->orderByDesc('price_cents')->orderByDesc('id'),
        };

        $cursor = $request->filled('cursor') ? Cursor::fromEncoded($request->string('cursor')->toString()) : null;
        if ($cursor !== null) {
            $this->boundByCursorRow($query, $sort, $cursor);
        }

        $perPage = $request->filled('per_page') ? $request->integer('per_page') : 20;

        return ListingResource::collection($query->cursorPaginate($perPage)->withQueryString());
    }

    /**
     * Laravel writes the cursor position as `(k < ?) or (k = ? and id < ?)`, which PostgreSQL cannot use as a btree bound: a deep page
     * walks the index from the top. The same position as a row comparison, `(k, id) < (?, ?)`, is a bound the index can start at.
     * It is redundant (Laravel's predicate stays and the two are equivalent), so the page is the same. The cursor has passed
     * `ListingIndexRequest` (the keys of this sort, an integer id, a date or an integer price), and its own flag gives the
     * direction: a cursor that points back reads the opposite way, so the operator is the mirror of the one of the sort (ADR 0070).
     *
     * @param  Builder<Listing>  $query
     */
    private function boundByCursorRow(Builder $query, ListingSort $sort, Cursor $cursor): void
    {
        [$column, $descending] = match ($sort) {
            ListingSort::Newest => ['created_at', true],
            ListingSort::PriceAsc => ['price_cents', false],
            ListingSort::PriceDesc => ['price_cents', true],
        };
        $operator = $descending === $cursor->pointsToNextItems() ? '<' : '>';
        $grammar = $query->getQuery()->getGrammar();

        $query->whereRaw("({$grammar->wrap($column)}, {$grammar->wrap('id')}) {$operator} (?, ?)", [$cursor->parameter($column), $cursor->parameter('id')]);
    }

    public function show(int $id): ListingResource
    {
        $listing = Listing::query()->withoutEmbedding()->with('dealer')->find($id);

        abort_if($listing === null, 404, 'Listing not found.');

        return ListingResource::make($listing);
    }
}
