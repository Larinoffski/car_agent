<?php

namespace App\Modules\Agent\Tools;

/**
 * What a tool with a side effect returns instead of doing the effect: the action it proposes. Nothing has happened
 * yet; the caller stores the proposal as a pending action, and only a person's explicit confirmation carries it out
 * (ADR 0058).
 */
final readonly class PendingActionProposal
{
    /**
     * @param  string  $type  What would be done, for example `create_dealer_lead`.
     * @param  array<string, mixed>  $payload  Everything the action needs when it is confirmed.
     * @param  string  $summary  What the person is asked to confirm, in words: shown to them as it is stored.
     */
    public function __construct(
        public string $type,
        public array $payload,
        public string $summary,
    ) {}
}
