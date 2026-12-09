<?php

namespace App\Modules\Agent\Loop;

/**
 * Why a run ended. Anything but `Completed` means the answer is the fallback.
 */
enum StopCause: string
{
    /** The model answered: through final_answer or in plain text. */
    case Completed = 'completed';

    /** The model still wanted tools after the last allowed step. */
    case StepLimit = 'step_limit';

    /** The tokens of all calls of the run reached the budget. */
    case TokenBudget = 'token_budget';

    /** The wall-clock limit passed. */
    case Timeout = 'timeout';

    /** A model call was cut off by its output limit. */
    case MaxTokens = 'max_tokens';

    /** The model answered with neither text nor a tool use. */
    case EmptyResponse = 'empty_response';

    /** The LlmClient threw. */
    case ProviderError = 'provider_error';

    /** The cost of the conversation's calls reached its ceiling (ADR 0066). */
    case CostLimit = 'cost_limit';
}
