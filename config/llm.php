<?php

return [

    /*
    | LLM client implementation (ADR 0022): fake (scripted), rule_based (a mock for demonstrations, ADR 0059),
    | anthropic (stub), openai (stub).
    */
    'provider' => env('LLM_PROVIDER', 'fake'),

];
