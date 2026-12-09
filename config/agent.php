<?php

return [

    /*
    | The agent loop (docs/agent.md, ADR 0053). The model name goes into every request to the LlmClient; the fake
    | client ignores it. 'max_output_tokens' is the limit of one model call.
    */
    'model' => env('AGENT_MODEL', 'default'),
    'max_output_tokens' => (int) env('AGENT_MAX_OUTPUT_TOKENS', 2048),

    /*
    | Limits of one run. Hitting one ends the run with a stop cause and a fallback answer, never an exception.
    | 'max_steps' counts model calls. 'token_budget' is the sum of input and output tokens of all calls of the run
    | (the input of every call repeats the earlier turns, so it grows with each step). It is a soft limit: it is
    | compared with the usage only between model calls, so one call can overshoot it. 'timeout_seconds' is wall
    | clock time, checked between model calls and before each tool call: a single call that hangs is the client's
    | timeout to cut. 'max_tool_calls_per_step' is how many tool calls of one model response are run; the rest of that
    | response is answered as not run.
    */
    'limits' => [
        'max_steps' => (int) env('AGENT_MAX_STEPS', 8),
        'token_budget' => (int) env('AGENT_TOKEN_BUDGET', 30000),
        'timeout_seconds' => (float) env('AGENT_TIMEOUT_SECONDS', 60),
        'max_tool_calls_per_step' => (int) env('AGENT_MAX_TOOL_CALLS_PER_STEP', 5),
    ],

    /*
    | What a tool result may hold (ToolOutput): one text from data is cut to 'max_field_chars' characters, the whole
    | JSON to 'max_result_bytes' bytes (trailing list items are dropped first).
    */
    'tools' => [
        'max_field_chars' => (int) env('AGENT_TOOL_MAX_FIELD_CHARS', 1500),
        'max_result_bytes' => (int) env('AGENT_TOOL_MAX_RESULT_BYTES', 8000),
    ],

    /*
    | The chat API (docs/agent.md, ADR 0057). 'tools' are the tools a chat run may use, by name, comma-separated in
    | the variable. 'history_max_chars' bounds what is sent to the model of the stored conversation: the most recent
    | messages whose JSON content adds up to this many characters, cut at the start of a turn. 'rate_limit_per_minute'
    | is per client address for POST /api/v1/chat, which can cost several model calls per request.
    |
    | 'actions_rate_limit_per_minute' is the allowance per client address of GET /api/v1/chat/{id} and of confirm and
    | decline together, which call no model.
    |
    | 'max_turns' is the number of turns a conversation may hold; the next message is refused with 422.
    |
    | One conversation runs one turn at a time (ADR 0057): a turn marks the conversation busy for 'busy_ceiling_seconds'
    | at most, which must exceed 'limits.timeout_seconds' plus the time of the call that is cut by the client's own
    | timeout; a crashed process is forgotten when it passes. Another request that finds the mark gets 409 with
    | 'Retry-After: busy_retry_after_seconds'.
    */
    'chat' => [
        'tools' => array_values(array_filter(array_map('trim', explode(',', (string) env('AGENT_CHAT_TOOLS', 'search_listings,get_listing,compare_listings,search_docs,create_dealer_lead'))))),
        'history_max_chars' => (int) env('AGENT_CHAT_HISTORY_MAX_CHARS', 60000),
        'rate_limit_per_minute' => (int) env('AGENT_CHAT_RATE_LIMIT_PER_MINUTE', 10),
        'actions_rate_limit_per_minute' => (int) env('AGENT_CHAT_ACTIONS_RATE_LIMIT_PER_MINUTE', 60),
        'max_turns' => (int) env('AGENT_CHAT_MAX_TURNS', 50),
        'busy_ceiling_seconds' => (int) env('AGENT_CHAT_BUSY_CEILING_SECONDS', 120),
        'busy_retry_after_seconds' => (int) env('AGENT_CHAT_BUSY_RETRY_AFTER_SECONDS', 5),
    ],

    /*
    | Actions the model proposes and a person confirms (ADR 0058). A pending action that is not confirmed within
    | 'expires_after_seconds' can no longer be.
    */
    'actions' => [
        'expires_after_seconds' => (int) env('AGENT_ACTION_EXPIRES_AFTER_SECONDS', 900),
    ],

    /*
    | How long a conversation is kept after its last use (php artisan conversations:purge, scheduled daily). Leads are not
    | touched. docs/agent.md says where the contact details of a conversation live.
    */
    'retention' => [
        'conversation_days' => (int) env('AGENT_CONVERSATION_RETENTION_DAYS', 30),
    ],

    /*
    | The answer judge (ADR 0067): the model it asks, the output limit of its call, and the score from which an answer
    | passes. Plumbing only: no real model has scored an answer, so 'pass_score' is a placeholder, not a calibrated value.
    */
    'judge' => [
        'model' => env('AGENT_JUDGE_MODEL', 'default'),
        'max_output_tokens' => (int) env('AGENT_JUDGE_MAX_OUTPUT_TOKENS', 512),
        'pass_score' => (int) env('AGENT_JUDGE_PASS_SCORE', 4),
        // Wall-clock budget of the judge's call for the retries of the client (ADR 0065): no run bounds it, so it has its own.
        'timeout_seconds' => (int) env('AGENT_JUDGE_TIMEOUT_SECONDS', 30),
    ],

];
