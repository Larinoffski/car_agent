<?php

namespace App\Modules\Agent\Answer;

use App\Modules\Agent\Tools\ToolCall;
use App\Modules\Knowledge\Retrieval\Citation;

/**
 * What the tools of earlier runs of the same conversation showed to the model: the listing ids and the document
 * citations of their successful results. The caller builds it from the tool calls it stored with those runs and
 * passes it to AgentLoop::run next to the history, so a follow-up answer may name an id or cite a passage from an
 * earlier turn (ADR 0055). The loop does not read ids out of the text of the history: text is what a model or a
 * listing wrote, a ToolCall is what a tool returned.
 */
final readonly class PriorGrounding
{
    /**
     * @param  list<int>  $listingIds
     * @param  list<Citation>  $citations
     */
    public function __construct(public array $listingIds = [], public array $citations = []) {}

    /** What both this and `$other` showed to the model; ids are not repeated. */
    public function with(self $other): self
    {
        return new self(array_values(array_unique([...$this->listingIds, ...$other->listingIds])), [...$this->citations, ...$other->citations]);
    }

    /**
     * @param  list<ToolCall>  $calls  Tool calls of earlier runs, in any order; failed calls are skipped, as in a run.
     */
    public static function fromToolCalls(array $calls): self
    {
        $ids = [];
        $citations = [];
        foreach ($calls as $call) {
            if ($call->result->isError) {
                continue;
            }
            array_push($ids, ...$call->result->listingIds);
            array_push($citations, ...$call->result->citations);
        }

        return new self(array_values(array_unique($ids)), $citations);
    }
}
