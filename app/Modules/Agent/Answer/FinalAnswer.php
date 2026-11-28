<?php

namespace App\Modules\Agent\Answer;

use App\Modules\Knowledge\Retrieval\Citation;

/**
 * What a run answers: the text for the user and the structure around it. After grounding, `listingIds` holds only
 * ids that a tool returned in the run and `citations` only passages that `search_docs` returned in the run.
 */
final readonly class FinalAnswer
{
    /**
     * @param  list<int>  $listingIds  The listings the answer recommends or refers to.
     * @param  list<Citation>  $citations  The document passages the answer relies on, as the tool returned them.
     * @param  list<string>  $followUpQuestions  Questions back to the user.
     */
    public function __construct(
        public string $answer,
        public array $listingIds = [],
        public array $citations = [],
        public array $followUpQuestions = [],
    ) {}
}
