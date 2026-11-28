<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Knowledge\Retrieval\Citation;

/**
 * What a tool returns: the text for the model and whether it is an error, plus the evidence the loop checks the
 * final answer against: the listing ids and the document citations that this result showed to the model.
 */
final readonly class ToolResult
{
    /**
     * @param  list<int>  $listingIds
     * @param  list<Citation>  $citations
     */
    public function __construct(
        public string $content,
        public bool $isError = false,
        public array $listingIds = [],
        public array $citations = [],
        public ?PendingActionProposal $pendingAction = null,
    ) {}

    /**
     * @param  list<int>  $listingIds
     * @param  list<Citation>  $citations
     */
    public static function ok(string $content, array $listingIds = [], array $citations = [], ?PendingActionProposal $pendingAction = null): self
    {
        return new self($content, false, $listingIds, $citations, $pendingAction);
    }

    public static function error(string $message): self
    {
        return new self(json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), true);
    }
}
