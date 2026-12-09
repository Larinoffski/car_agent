<?php

namespace App\Modules\Agent\Answer;

final readonly class GroundingResult
{
    /**
     * @param  list<string>  $violations  One line per id or citation that was dropped, saying which and why.
     */
    public function __construct(public FinalAnswer $answer, public array $violations) {}
}
