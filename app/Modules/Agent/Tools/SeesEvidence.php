<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Agent\Answer\PriorGrounding;

/**
 * For a tool that must know what the conversation has shown to the model: the executor gives it the listing ids and
 * citations returned so far, by earlier turns and by earlier calls of this run, before it runs. The tool itself stays
 * stateless: `withEvidence` returns a copy that holds the evidence, so a registered tool is never changed.
 */
interface SeesEvidence
{
    public function withEvidence(PriorGrounding $evidence): Tool;
}
