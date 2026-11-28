<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Listings\Models\Listing;

/**
 * Two to four listings side by side, with the differences computed here so the model does not do the arithmetic.
 */
final readonly class CompareListingsTool implements Tool
{
    public const int MIN_IDS = 2;

    public const int MAX_IDS = 4;

    /** Attributes that are compared by equality. */
    private const array CATEGORICAL = ['make', 'model', 'body_type', 'transmission', 'fuel_type'];

    public function __construct(private ToolOutput $output) {}

    public function name(): string
    {
        return 'compare_listings';
    }

    public function description(): string
    {
        return 'Compare '.self::MIN_IDS.' to '.self::MAX_IDS.' listings by id, side by side: year, mileage, price, '
            .'body type, transmission, fuel type and dealer, plus the price, mileage and year differences and the '
            .'attributes that differ. Any unknown id makes the whole call an error.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer', 'minimum' => 1],
                    'minItems' => self::MIN_IDS,
                    'maxItems' => self::MAX_IDS,
                    'uniqueItems' => true,
                    'description' => 'The listing ids to compare.',
                ],
            ],
            'required' => ['ids'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $input): ToolResult
    {
        /** @var list<int> $ids */
        $ids = array_values(array_filter((array) ($input['ids'] ?? []), is_int(...)));

        if ($ids === []) {
            return ToolResult::error('No listing ids were given.');
        }

        $found = Listing::query()->withoutEmbedding()->with('dealer')->whereIn('id', $ids)->get()->keyBy('id');
        $missing = array_values(array_filter($ids, static fn (int $id): bool => ! $found->has($id)));
        if ($missing !== []) {
            return ToolResult::error('There is no listing with id '.implode(', ', $missing).'.');
        }

        /** @var non-empty-list<Listing> $listings */
        $listings = array_map(static fn (int $id): Listing => $found->get($id) ?? throw new \LogicException("Listing {$id} vanished."), $ids);

        return ToolResult::ok($this->output->encodeShrinking(fn (ToolOutput $output): array => [
            'listings' => array_map(fn (Listing $listing): array => $this->row($listing, $output), $listings),
            'differences' => [
                'price_cents' => $this->spread($listings, static fn (Listing $l): int => $l->price_cents),
                'mileage_km' => $this->spread($listings, static fn (Listing $l): int => $l->mileage_km),
                'year' => $this->spread($listings, static fn (Listing $l): int => $l->year),
                'attributes_that_differ' => $this->differing($listings),
            ],
        ])->json, $ids);
    }

    /** @return array<string, mixed> */
    private function row(Listing $listing, ToolOutput $output): array
    {
        $dealer = $listing->dealer ?? throw new \LogicException("Listing {$listing->id} has no dealer.");

        return [
            'id' => $listing->id,
            'title' => $output->text($listing->title),
            'make' => $output->text($listing->make),
            'model' => $output->text($listing->model),
            'year' => $listing->year,
            'mileage_km' => $listing->mileage_km,
            'price_cents' => $listing->price_cents,
            'body_type' => $listing->body_type->value,
            'transmission' => $listing->transmission->value,
            'fuel_type' => $listing->fuel_type->value,
            'dealer' => ['name' => $output->text($dealer->name), 'city' => $output->text($dealer->city)],
        ];
    }

    /**
     * @param  non-empty-list<Listing>  $listings
     * @param  callable(Listing): int  $value
     * @return array{lowest_id: int, highest_id: int, delta: int} On a tie the listing named first wins.
     */
    private function spread(array $listings, callable $value): array
    {
        $lowest = $highest = $listings[0];
        foreach ($listings as $listing) {
            $lowest = $value($listing) < $value($lowest) ? $listing : $lowest;
            $highest = $value($listing) > $value($highest) ? $listing : $highest;
        }

        return ['lowest_id' => $lowest->id, 'highest_id' => $highest->id, 'delta' => $value($highest) - $value($lowest)];
    }

    /**
     * @param  list<Listing>  $listings
     * @return list<string>
     */
    private function differing(array $listings): array
    {
        $differing = [];
        foreach (self::CATEGORICAL as $attribute) {
            $values = array_map(static function (Listing $listing) use ($attribute): string {
                $value = $listing->{$attribute};

                return $value instanceof \BackedEnum ? (string) $value->value : (string) $value;
            }, $listings);

            if (count(array_unique($values)) > 1) {
                $differing[] = $attribute;
            }
        }

        return $differing;
    }
}
