<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Agent\Language\LanguageDetector;
use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Search\ListingSearch;
use App\Modules\Listings\Search\ListingSearchHit;
use App\Shared\Translation\Language;

/**
 * Hybrid search over the active listings (ListingSearch), as compact summaries: enough to choose from, not the
 * description. `get_listing` has the rest. The search is in the language of the query: the model may set `language`,
 * otherwise it is detected from the query it wrote (a heuristic, see LanguageDetector) and the result says which was used.
 */
final readonly class SearchListingsTool implements Tool
{
    public const int DEFAULT_LIMIT = 5;

    public const int MAX_LIMIT = 10;

    public function __construct(private ListingSearch $search, private ToolOutput $output) {}

    public function name(): string
    {
        return 'search_listings';
    }

    public function description(): string
    {
        return 'Search the active car listings with a free-text query, optionally narrowed by make, model, body type, '
            .'transmission or fuel type. Returns up to '.self::MAX_LIMIT.' summaries (id, title, year, price in cents, '
            .'mileage, body type, transmission, fuel type, dealer, score). The score is comparable only within one result. '
            .'The query is searched in its own language (en, fr or es; the listings are translated, the translation is not fluent): '
            .'write the query in the language of the user and set `language` when it is not English. '
            .'An empty list means nothing matched; try a broader query or fewer filters.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'What the user is looking for, in plain words.'],
                'make' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Exact make, for example Toyota.'],
                'model' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Exact model, for example Camry.'],
                'body_type' => ['type' => 'string', 'enum' => array_column(BodyType::cases(), 'value')],
                'transmission' => ['type' => 'string', 'enum' => array_column(Transmission::cases(), 'value')],
                'fuel_type' => ['type' => 'string', 'enum' => array_column(FuelType::cases(), 'value')],
                'language' => ['type' => 'string', 'enum' => array_column(Language::cases(), 'value'), 'description' => 'Language of the query. Default: detected from the query.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'How many listings to return, default '.self::DEFAULT_LIMIT.'.'],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $input): ToolResult
    {
        $filters = array_intersect_key($input, array_flip(['make', 'model', 'body_type', 'transmission', 'fuel_type']));
        $limit = is_int($input['limit'] ?? null) ? $input['limit'] : self::DEFAULT_LIMIT;

        $query = is_string($input['query'] ?? null) ? $input['query'] : '';
        $language = Language::tryFrom(is_string($input['language'] ?? null) ? $input['language'] : '') ?? LanguageDetector::detect($query);

        /** @var array<string, string|int> $filters */
        $hits = $this->search->search(SearchMode::Hybrid, $query, $limit, $filters, $language);

        $encoded = $this->output->encode(['language' => $language->value, 'results' => array_map($this->summary(...), $hits)], 'results');

        return ToolResult::ok($encoded->json, array_slice(array_map(static fn (ListingSearchHit $hit): int => $hit->listing->id, $hits), 0, $encoded->kept));
    }

    /** @return array<string, mixed> */
    private function summary(ListingSearchHit $hit): array
    {
        $listing = $hit->listing;
        $dealer = $listing->dealer ?? throw new \LogicException("Listing {$listing->id} has no dealer.");

        return [
            'id' => $listing->id,
            'title' => $this->output->text($listing->title),
            'year' => $listing->year,
            'price_cents' => $listing->price_cents,
            'mileage_km' => $listing->mileage_km,
            'body_type' => $listing->body_type->value,
            'transmission' => $listing->transmission->value,
            'fuel_type' => $listing->fuel_type->value,
            'dealer' => ['name' => $this->output->text($dealer->name), 'city' => $this->output->text($dealer->city)],
            'score' => round($hit->score, 6),
        ];
    }
}
