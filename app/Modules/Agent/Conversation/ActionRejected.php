<?php

namespace App\Modules\Agent\Conversation;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The action exists but cannot be confirmed or declined now. The message says why and is safe to show to a person.
 */
final class ActionRejected extends RuntimeException
{
    private function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function expired(): self
    {
        return new self('The action expired before it was confirmed. Ask for it again.', 410);
    }

    public static function listingUnavailable(): self
    {
        return new self('The listing is no longer available, so the request was not sent.', 409);
    }

    public static function notPending(PendingActionStatus $status): self
    {
        return new self("The action cannot be changed: it was {$status->value}.", 409);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status);
    }
}
