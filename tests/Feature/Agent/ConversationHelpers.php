<?php

use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;

// Helpers of the tests of conversations and the chat API. Each test file requires it, so a file can be run alone.

const CHAT_READ_TOOLS = ['search_listings', 'get_listing', 'compare_listings', 'search_docs'];

/** @param  array<string, mixed>  $input */
function scriptedTool(string $id, string $name, array $input): LlmResponse
{
    return new LlmResponse([new ToolUseBlock($id, $name, $input)], StopReason::ToolUse, new Usage(10, 5), 'fake-model');
}

/** @param  array<string, mixed>  $extra */
function scriptedFinal(string $answer, array $extra = [], string $id = 'f1'): LlmResponse
{
    return scriptedTool($id, 'final_answer', ['answer' => $answer, ...$extra]);
}

function scriptedText(string $text): LlmResponse
{
    return new LlmResponse([new TextBlock($text)], StopReason::EndTurn, new Usage(10, 5), 'fake-model');
}
