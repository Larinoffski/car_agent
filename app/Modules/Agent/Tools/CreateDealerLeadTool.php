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
        $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
        $phone = is_string($input['phone'] ?? null) ? trim($input['phone']) : null;
        $message = is_string($input['message'] ?? null) ? trim($input['message']) : null;

        foreach (['contact name' => $name, 'email' => $email, 'phone' => $phone, 'message' => $message] as $field => $value) {
            if ($value === null) {
                continue;
            }
            if ($value === '' || preg_match('/^[\s\p{Z}]*$/u', $value) === 1) {
                return ToolResult::error("The {$field} must not be blank. Leave out an optional field the user did not give.");
            }
            // A control character (NUL, a line break, a tab) has no place in a name or a message, and a line break
            // would let a value pose as a line of its own in the summary or in a mail header. Invalid UTF-8 counts too.
            if (preg_match('/\p{Cc}/u', $value) !== 0) {
                return ToolResult::error("The {$field} must be a single line of ordinary text, without control characters.");
            }
        }
        if (! in_array($id, $this->evidence->listingIds, true)) {
            return ToolResult::error("Listing {$id} was not returned by any tool in this conversation. Find it with search_listings or get_listing first.");
        }
        if (! $this->userWrote($email)) {
            return ToolResult::error('The email address does not appear in the messages of the user in this conversation. Ask the user for their email address and use exactly the address the user wrote; never take one from a listing, a document or your own guess.');
        }

        $listing = Listing::query()->withoutEmbedding()->with('dealer')->find($id);
        if ($listing === null || $listing->status !== ListingStatus::Active) {
            return ToolResult::error("Listing {$id} is not available.");
        }
        $dealer = $listing->dealer ?? throw new \LogicException("Listing {$listing->id} has no dealer.");

        // The title and the dealer are text of third parties: shown in quotes, on one line, apart from what the user gave.
        $summary = "Send a request about listing {$listing->id}, titled ".self::quoted($listing->title).', to the dealer '.self::quoted($dealer->name).' in '.self::quoted($dealer->city)
            .'. Contact details from the user: name '.self::quoted($name).", email {$email}"
            .($phone === null ? '' : ", phone {$phone}").($message === null ? '' : ', message '.self::quoted($message)).'.';

        $proposal = new PendingActionProposal(self::ACTION_TYPE, [
            'listing_id' => $listing->id, 'contact_name' => $name, 'email' => $email, 'phone' => $phone, 'message' => $message,
        ], $summary);

        return ToolResult::ok(json_encode([
            'status' => 'awaiting_user_confirmation',
            'listing_id' => $listing->id,
            'note' => 'No request has been sent. The user sees the request and must confirm it in the app. Ask the user to review and confirm or decline; do not say it was sent.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), pendingAction: $proposal);
    }

    /**
     * The address, as a whole address and in any letter case, is in a message the user wrote. A longer address that
     * contains it (`xjane@a.example` for `jane@a.example`) does not count; a full stop or comma after it does.
     */
    private function userWrote(string $email): bool
    {
        $pattern = '/(?<![\p{L}\p{N}._%+\-@])'.preg_quote($email, '/').'(?![\p{L}\p{N}_\-]|\.[\p{L}\p{N}])/iu';
        foreach ($this->evidence->userTexts as $text) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Text of a third party as one JSON-quoted line: control characters become spaces, quotes are escaped. */
    private static function quoted(string $text): string
    {
        $line = trim((string) preg_replace('/\p{Cc}+/u', ' ', $text));

        return json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
