<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Listings\Models\Listing;

/**
 * One listing in full, description included.
 */
final readonly class GetListingTool implements Tool
{
    public function __construct(private ToolOutput $output) {}

    public function name(): string
    {
        return 'get_listing';
    }

    public function description(): string
    {
        return 'Get the full details of one listing by its id, including the description and the dealer. '
            .'Use it for an id returned by search_listings. An unknown id is an error.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The listing id.']],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $input): ToolResult
    {
        $id = is_int($input['id'] ?? null) ? $input['id'] : 0;
        $listing = Listing::query()->withoutEmbedding()->with('dealer')->find($id);

        if ($listing === null) {
            return ToolResult::error("There is no listing with id {$id}.");
        }

        $dealer = $listing->dealer ?? throw new \LogicException("Listing {$listing->id} has no dealer.");

        return ToolResult::ok($this->output->encodeShrinking(static fn (ToolOutput $output): array => [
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
            'status' => $listing->status->value,
            'description' => $output->text($listing->description),
            'dealer' => [
                'id' => $dealer->id,
                'name' => $output->text($dealer->name),
                'city' => $output->text($dealer->city),
                'province' => $output->text($dealer->province),
            ],
        ])->json, [$listing->id]);
    }
}
