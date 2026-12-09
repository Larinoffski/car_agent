<?php

namespace App\Modules\Listings\GraphQL;

use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Http\Resources\ListingSearchHitResource;
use App\Modules\Listings\Search\ListingSearch;
use App\Modules\Listings\Search\ListingSearchHit;
use App\Modules\Listings\Search\ListingSearchRules;
use App\Shared\Http\UnsafeText;
use App\Shared\Translation\Language;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The resolver of Query.searchListings (graphql/schema.graphql): the arguments go through the rules of the REST search
 * (ListingSearchRules, UnsafeText) into ListingSearch, and every hit is shown as the REST search shows it
 * (ListingSearchHitResource), so that the two APIs cannot differ in what they return.
 */
final class SearchListings
{
    /**
     * What one search costs next to a plain field (cost 1): it runs the embedder and an index scan. With
     * `lighthouse.security.max_query_complexity` it bounds how many searches one request may ask for.
     */
    private const int SEARCH_COMPLEXITY = 25;

    /** GraphQL argument => the name the shared rules know. */
    private const array FILTER_FIELDS = [
        'make' => 'make',
        'model' => 'model',
        'bodyType' => 'body_type',
        'transmission' => 'transmission',
        'fuelType' => 'fuel_type',
        'dealerId' => 'dealer_id',
    ];

    public function __construct(private readonly ListingSearch $search) {}

    /**
     * @param  array<string, mixed>  $args
     * @return list<array<string, mixed>>
     */
    public function __invoke(mixed $root, array $args): array
    {
        $input = $this->validated($args);

        $hits = $this->search->search(
            SearchMode::from($input['mode']),
            trim($input['q']),
            $input['limit'],
            $this->filters($input),
            Language::from($input['lang']),
        );

        return array_map(fn (ListingSearchHit $hit): array => $this->present($hit, $input['lang']), $hits);
    }

    public static function complexity(int $childrenComplexity): int
    {
        return self::SEARCH_COMPLEXITY + $childrenComplexity;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{q: string, mode: string, lang: string, limit: int, make: ?string, model: ?string, body_type: ?string, transmission: ?string, fuel_type: ?string, dealer_id: ?int}
     */
    private function validated(array $args): array
    {
        $filter = is_array($args['filter'] ?? null) ? $args['filter'] : [];
        $data = [
            'q' => $args['query'],
            'mode' => $args['mode'] ?? SearchMode::Hybrid->value,
            'lang' => $args['lang'] ?? Language::En->value,
            'limit' => $args['limit'] ?? ListingSearchRules::DEFAULT_LIMIT,
        ];
        foreach (self::FILTER_FIELDS as $argument => $field) {
            $data[$field] = $filter[$argument] ?? null;
        }

        $validator = Validator::make($data, ListingSearchRules::search(), [], $this->argumentNames());
        $validator->after(function (\Illuminate\Contracts\Validation\Validator $validator) use ($data): void {
            foreach (ListingSearchRules::TEXT_FIELDS as $field) {
                if (UnsafeText::in($data[$field])) {
                    $validator->errors()->add($field, "The $field field must be valid text.");
                }
            }
        });

        if ($validator->fails()) {
            $names = $this->argumentNames();

            throw ValidationException::withMessages(array_combine(
                array_map(fn (string $field): string => $names[$field] ?? $field, array_keys($validator->errors()->messages())),
                $validator->errors()->messages(),
            ));
        }

        /** @var array{q: string, mode: string, lang: string, limit: int, make: ?string, model: ?string, body_type: ?string, transmission: ?string, fuel_type: ?string, dealer_id: ?int} */
        return $data;
    }

    /**
     * @param  array{q?: string, mode?: string, limit?: int, lang?: string, make: ?string, model: ?string, body_type: ?string, transmission: ?string, fuel_type: ?string, dealer_id: ?int}  $input
     * @return array<string, string|int>
     */
    private function filters(array $input): array
    {
        $filters = [];
        foreach (self::FILTER_FIELDS as $field) {
            $value = is_string($input[$field]) ? trim($input[$field]) : $input[$field];

            if ($value !== null && $value !== '') {
                $filters[$field] = $value;
            }
        }

        return $filters;
    }

    /** @return array<string, string> Name in the shared rules => name of the GraphQL argument. */
    private function argumentNames(): array
    {
        return ['q' => 'query', ...array_map(fn (string $argument): string => "filter.$argument", array_flip(self::FILTER_FIELDS))];
    }

    /** @return array<string, mixed> */
    private function present(ListingSearchHit $hit, string $language): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode(ListingSearchHitResource::make($hit)->resolve()), true, flags: JSON_THROW_ON_ERROR);

        return [...array_combine(array_map(Str::camel(...), array_keys($payload)), $payload), 'language' => $language, 'translation' => $payload['translation'] ?? null];
    }
}
