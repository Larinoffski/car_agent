<?php

namespace App\Modules\Knowledge\Retrieval;

/**
 * What a relevance rule selects: the relevant chunks, grouped into relevant passages, and the relevant documents.
 */
final readonly class RelevantSet
{
    /**
     * @param  array<int, int>  $groups  Relevant chunk id => id of its group. Relevant chunks of one document that overlap one another form one group: they hold the same text, so retrieving either is retrieving that passage once.
     * @param  list<int>  $documentIds
     */
    public function __construct(public array $groups, public array $documentIds) {}

    /** @return list<int> One id per relevant passage. */
    public function groupIds(): array
    {
        return array_values(array_unique($this->groups));
    }
}
