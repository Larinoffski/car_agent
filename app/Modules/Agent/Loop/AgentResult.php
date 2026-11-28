<?php

namespace App\Modules\Agent\Loop;

use App\Modules\Agent\Answer\FinalAnswer;
use App\Modules\Agent\Tools\ToolCall;
use App\Shared\Llm\Message;
use App\Shared\Llm\Usage;

/**
 * Everything a run produced. The loop never throws for a model's behaviour or a limit: it returns this, with the
 * cause in `stopCause`.
 */
final readonly class AgentResult
{
    /**
     * @param  FinalAnswer  $answer  Grounded; the fallback text when `stopCause` is not Completed.
     * @param  list<Message>  $transcript  The messages of this run, from the user message on; not the history it was given. Every tool use is answered, so the list can be stored and sent again.
     * @param  list<ToolCall>  $toolCalls  Calls of registry tools, in order, valid or not; `final_answer` is not among them.
     * @param  int  $steps  Model calls made.
     * @param  list<string>  $groundingViolations  Ids and citations the answer named that no tool of the run returned; they are dropped from `answer`.
     * @param  bool  $plainTextAnswer  The model ended with text instead of calling final_answer; `answer` wraps that text.
     */
    public function __construct(
        public FinalAnswer $answer,
        public array $transcript,
        public array $toolCalls,
        public Usage $usage,
        public int $steps,
        public StopCause $stopCause,
        public array $groundingViolations = [],
        public bool $plainTextAnswer = false,
    ) {}
}
