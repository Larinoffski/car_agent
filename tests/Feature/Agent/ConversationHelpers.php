<?php

use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\TurnOutcome;
use App\Shared\Llm\FakeLlmClient;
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

const CHAT_ALL_TOOLS = [...CHAT_READ_TOOLS, 'create_dealer_lead'];

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leadInput(int $listingId, array $overrides = []): array
{
    return ['listing_id' => $listingId, 'contact_name' => 'Jane Buyer', 'email' => 'jane.buyer@buyer.example', 'phone' => '+1 403 555 0142', 'message' => 'I would like a test drive.', ...$overrides];
}

/**
 * One turn in which the model finds the listing (unless the conversation has seen it) and proposes a lead for it.
 *
 * @param  array<string, mixed>  $overrides
 * @param  string  $say  What the user writes; the tool accepts an email only if it appears in the user's own messages.
 */
function proposeLead(int $listingId, ?string $conversationId = null, array $overrides = [], string $say = 'Contact the dealer about the Camry. I am Jane Buyer, jane.buyer@buyer.example.'): TurnOutcome
{
    $fake = app(FakeLlmClient::class);
    if ($conversationId === null) {
        $fake->push(scriptedTool('t1', 'search_listings', ['query' => 'toyota camry']));
    }
    $fake->push(scriptedTool('t2', 'create_dealer_lead', leadInput($listingId, $overrides)), scriptedFinal('Please confirm the request below.', id: 'f1'));

    return app(ConversationService::class)->turn($conversationId, $say, CHAT_ALL_TOOLS);
}
