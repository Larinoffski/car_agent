<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Agent\Answer\PriorGrounding;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;

/**
 * Proposes a request to a dealer about a listing. It never creates one: it checks the proposal, returns it as a
 * pending action and tells the model that the user has to confirm (ADR 0058). The listing id must be one that a tool
 * returned in this conversation, which the executor tells the tool through SeesEvidence.
 */
final readonly class CreateDealerLeadTool implements SeesEvidence, Tool
{
    public const string ACTION_TYPE = 'create_dealer_lead';

    public function __construct(private PriorGrounding $evidence = new PriorGrounding) {}

    public function withEvidence(PriorGrounding $evidence): Tool
    {
        return new self($evidence);
    }

    public function name(): string
    {
        return self::ACTION_TYPE;
    }

    public function description(): string
    {
        return 'Propose a request to the dealer of a listing, for example to book a test drive. Use it only when the user '
            .'explicitly asks to contact the dealer about a listing and has given a name and an email; never invent contact '
            .'details. This does NOT send anything: the user sees the request and must confirm it in the app. After calling '
            .'it, tell the user to review and confirm or decline; never say the request was sent. The listing id must come '
            .'from a search or get_listing result in this conversation.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'listing_id' => ['type' => 'integer', 'minimum' => 1],
                'contact_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254],
                'phone' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 32],
                'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000],
            ],
            'required' => ['listing_id', 'contact_name', 'email'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $input): ToolResult
    {
        $id = is_int($input['listing_id'] ?? null) ? $input['listing_id'] : 0;
        $name = is_string($input['contact_name'] ?? null) ? trim($input['contact_name']) : '';
        $email = is_string($input['email'] ?? null) ? $input['email'] : '';
        if ($name === '') {
            return ToolResult::error('The contact name must not be blank.');
        }
        if (! in_array($id, $this->evidence->listingIds, true)) {
            return ToolResult::error("Listing {$id} was not returned by any tool in this conversation. Find it with search_listings or get_listing first.");
        }

        $listing = Listing::query()->withoutEmbedding()->with('dealer')->find($id);
        if ($listing === null || $listing->status !== ListingStatus::Active) {
            return ToolResult::error("Listing {$id} is not available.");
        }
        $dealer = $listing->dealer ?? throw new \LogicException("Listing {$listing->id} has no dealer.");

        $phone = is_string($input['phone'] ?? null) ? $input['phone'] : null;
        $message = is_string($input['message'] ?? null) ? $input['message'] : null;
        $summary = "Send a request about \"{$listing->title}\" (listing {$listing->id}) to {$dealer->name} in {$dealer->city}, as {$name}, {$email}"
            .($phone === null ? '' : ", phone {$phone}").($message === null ? '' : ", message: \"{$message}\"").'.';

        $proposal = new PendingActionProposal(self::ACTION_TYPE, [
            'listing_id' => $listing->id, 'contact_name' => $name, 'email' => $email, 'phone' => $phone, 'message' => $message,
        ], $summary);

        return ToolResult::ok(json_encode([
            'status' => 'awaiting_user_confirmation',
            'listing_id' => $listing->id,
            'note' => 'No request has been sent. The user sees the request and must confirm it in the app. Ask the user to review and confirm or decline; do not say it was sent.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), pendingAction: $proposal);
    }
}
