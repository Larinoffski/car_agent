<?php

return [

    /*
    | LLM client implementation (ADR 0022): fake (scripted), anthropic (stub), openai (stub).
    */
    'provider' => env('LLM_PROVIDER', 'fake'),

];
