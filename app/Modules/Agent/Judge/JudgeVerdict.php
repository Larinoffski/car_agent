<?php

namespace App\Modules\Agent\Judge;

/** A validated verdict of the judge: a score from 1 to 5 and the reasons for it. */
final readonly class JudgeVerdict
{
    /** @param  list<string>  $reasons */
    public function __construct(public int $score, public array $reasons) {}

    public function passes(int $passScore): bool
    {
        return $this->score >= $passScore;
    }
}
