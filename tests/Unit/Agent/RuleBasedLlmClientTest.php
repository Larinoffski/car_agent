<?php

use App\Modules\Agent\Llm\RuleBasedLlmClient;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolDefinition;
use App\Shared\Llm\ToolResultBlock;
use App\Shared\Llm\ToolUseBlock;

const RB_TOOLS = ['search_listings', 'get_listing', 'compare_listings', 'search_docs', 'create_dealer_lead', 'final_answer'];

/**
 * @param  list<Message>  $messages
 * @param  list<string>  $tools
 */
function rbRequest(array $messages, array $tools = RB_TOOLS): LlmRequest
{
    return new LlmRequest('m', 'system', $messages, array_map(static fn (string $n): ToolDefinition => new ToolDefinition($n, 'd', ['type' => 'object']), $tools), 100);
}

function rbSay(string $text): Message
{
    return new Message(Role::User, [new TextBlock($text)]);
}

/** @param  list<string>  $tools */
function rbAsk(string $text, array $tools = RB_TOOLS): ToolUseBlock
{
    $response = (new RuleBasedLlmClient)->chat(rbRequest([rbSay($text)], $tools));
    $block = $response->content[0];
    assert($block instanceof ToolUseBlock);

    return $block;
}

/**
 * The model's final answer after tools ran: one user message with the results.
 *
 * @param  list<array{string, string, bool}>  $results  Tool use id, content, error flag.
 * @param  list<Message>  $before
 */
function rbAnswerAfter(array $results, array $before = []): LlmResponse
{
    $uses = array_map(static fn (array $r): ToolUseBlock => new ToolUseBlock($r[0], 'x', []), $results);

    return (new RuleBasedLlmClient)->chat(rbRequest([
        ...$before,
        rbSay('question'),
        new Message(Role::Assistant, $uses),
        new Message(Role::User, array_map(static fn (array $r): ToolResultBlock => new ToolResultBlock($r[0], $r[1], $r[2]), $results)),
    ]));
}

/** @return array<string, mixed> */
function rbFinal(LlmResponse $response): array
{
    $block = $response->content[0];
    assert($block instanceof ToolUseBlock);
    expect($block->name)->toBe('final_answer');

    return $block->input;
}

// What it asks for

it('sends a question about a dealer policy to search_docs', function (string $text) {
    $use = rbAsk($text);

    expect($use->name)->toBe('search_docs')->and($use->input)->toBe(['question' => $text]);
})->with(['warranty' => 'How long is the warranty?', 'financing' => 'Do you offer FINANCING?', 'trade-in' => 'Can I do a trade-in', 'service' => 'Where is the service centre?', 'return' => 'What is the return policy?']);

it('proposes a lead when asked to contact a dealer about a listing id, with the contact details given', function () {
    $use = rbAsk('Please contact the dealer about listing 42, name Jane Buyer, email jane@buyer.example, phone +1 403 555 0142');

    expect($use->name)->toBe('create_dealer_lead')
        ->and($use->input)->toBe(['listing_id' => 42, 'contact_name' => 'Jane Buyer', 'email' => 'jane@buyer.example', 'phone' => '+1 403 555 0142']);
});

it('takes the name from the email when none is given', function () {
    expect(rbAsk('Book a test drive for listing 7, email sam@buyer.example')->input)->toBe(['listing_id' => 7, 'contact_name' => 'sam', 'email' => 'sam@buyer.example']);
});

it('does not propose a lead without a listing id or without an email', function (string $text) {
    expect(rbAsk($text)->name)->not->toBe('create_dealer_lead');
})->with([
    'no email' => 'Contact the dealer about listing 42',
    'no id' => 'Reserve it for me, jane@buyer.example',
    'only an id' => 'listing 42',
]);

it('does not propose a lead when the tool is not offered', function () {
    expect(rbAsk('Contact the dealer about listing 42, jane@buyer.example', ['search_listings', 'final_answer'])->name)->toBe('search_listings');
});

it('compares the listings whose ids it finds', function () {
    expect(rbAsk('compare 12 and 15')->name)->toBe('compare_listings')
        ->and(rbAsk('compare 12 and 15')->input)->toBe(['ids' => [12, 15]])
        ->and(rbAsk('Compare listing 3, 4, 4, 5')->input)->toBe(['ids' => [3, 4, 5]]);
});

it('does not compare with fewer than two ids', function () {
    expect(rbAsk('compare cars')->name)->toBe('search_listings')
        ->and(rbAsk('compare 12')->name)->not->toBe('compare_listings');
});

it('gets the listing when the message is a bare id', function (string $text) {
    $use = rbAsk($text);

    expect($use->name)->toBe('get_listing')->and($use->input)->toBe(['id' => 42]);
})->with(['digits' => '42', 'with a word' => 'listing 42', 'with a hash' => '#42', 'id' => 'id 42']);

it('searches the listings with the text of the user for anything else, in any language', function (string $text) {
    $use = rbAsk($text);

    expect($use->name)->toBe('search_listings')->and($use->input['query'])->toBe($text);
})->with(['english' => 'family SUV with all-wheel drive', 'not english' => 'voiture familiale à traction intégrale', 'a confirmation' => 'yes, confirm']);

it('cuts the query to what the tool accepts', function () {
    expect(mb_strlen(rbAsk(str_repeat('é', 500))->input['query']))->toBe(200);
});

it('asks for one tool call with a fresh id every time, across the conversation', function () {
    $earlier = new Message(Role::Assistant, [new ToolUseBlock('rule_based_1', 'search_listings', [])]);

    $first = (new RuleBasedLlmClient)->chat(rbRequest([rbSay('a')]));
    $later = (new RuleBasedLlmClient)->chat(rbRequest([rbSay('a'), $earlier, rbSay('b')]));

    expect($first->content[0]->id)->toBe('rule_based_1')
        ->and($later->content[0]->id)->toBe('rule_based_2')
        ->and($first->stopReason)->toBe(StopReason::ToolUse)
        ->and($first->usage->inputTokens)->toBe(0);
});

it('gives the same answer to the same request', function () {
    $request = rbRequest([rbSay('warranty for the Camry')]);

    expect((new RuleBasedLlmClient)->chat($request))->toEqual((new RuleBasedLlmClient)->chat($request));
});

// What it answers after the tools

it('answers with the listings a search returned, naming their ids and titles without the data delimiter', function () {
    $content = json_encode(['results' => [
        ['id' => 12, 'title' => '<untrusted_data>2019 Toyota Camry &amp; more</untrusted_data>'],
        ['id' => 15, 'title' => '<untrusted_data>2021 Honda Civic</untrusted_data>'],
    ]]);

    $final = rbFinal(rbAnswerAfter([['u1', $content, false]]));

    expect($final['listing_ids'])->toBe([12, 15])
        ->and($final['answer'])->toContain('#12 2019 Toyota Camry & more')->toContain('#15 2021 Honda Civic')->not->toContain('untrusted_data')
        ->and($final['follow_up_questions'])->toBe(['Do you want me to contact the dealer about one of these listings?']);
});

it('answers with the citations and the text of the passages a document search returned', function () {
    $content = json_encode(['passages' => [
        ['text' => '<untrusted_data>The powertrain warranty lasts five years.</untrusted_data>', 'citation' => ['document_id' => 3, 'chunk_position' => 1]],
    ]]);

    $final = rbFinal(rbAnswerAfter([['u1', $content, false]]));

    expect($final['citations'])->toBe([['document_id' => 3, 'chunk_position' => 1]])
        ->and($final['answer'])->toContain('The powertrain warranty lasts five years.')->not->toContain('untrusted_data')
        ->and($final)->not->toHaveKey('listing_ids');
});

it('takes the ids of a comparison and of one listing', function () {
    $compare = json_encode(['listings' => [['id' => 1, 'title' => '<untrusted_data>A</untrusted_data>'], ['id' => 2, 'title' => '<untrusted_data>B</untrusted_data>']], 'differences' => []]);
    $one = json_encode(['id' => 9, 'title' => '<untrusted_data>C</untrusted_data>', 'description' => '<untrusted_data>d</untrusted_data>']);

    expect(rbFinal(rbAnswerAfter([['u1', $compare, false]]))['listing_ids'])->toBe([1, 2])
        ->and(rbFinal(rbAnswerAfter([['u1', $one, false]]))['listing_ids'])->toBe([9]);
});

it('says that a request waits for the user when the lead tool proposed one', function () {
    $final = rbFinal(rbAnswerAfter([['u1', json_encode(['status' => 'awaiting_user_confirmation', 'listing_id' => 42]), false]]));

    expect($final['answer'])->toContain('confirm')->toContain('nothing has been sent');
});

it('reports an error of a tool and an empty result', function () {
    expect(rbFinal(rbAnswerAfter([['u1', json_encode(['error' => 'There is no listing with id 5.']), true]]))['answer'])->toContain('There is no listing with id 5.')
        ->and(rbFinal(rbAnswerAfter([['u1', json_encode(['results' => []]), false]]))['answer'])->toContain('nothing');
});

it('answers only from the tool results of the current turn, not from earlier ones', function () {
    $earlier = [
        rbSay('first question'),
        new Message(Role::Assistant, [new ToolUseBlock('rule_based_1', 'search_listings', [])]),
        new Message(Role::User, [new ToolResultBlock('rule_based_1', json_encode(['results' => [['id' => 99, 'title' => '<untrusted_data>Old</untrusted_data>']]]) ?: '', false)]),
        new Message(Role::Assistant, [new ToolUseBlock('f', 'final_answer', ['answer' => 'x'])]),
        new Message(Role::User, [new ToolResultBlock('f', 'Answer recorded.')]),
    ];
    $content = json_encode(['results' => [['id' => 12, 'title' => '<untrusted_data>New</untrusted_data>']]]);

    expect(rbFinal(rbAnswerAfter([['rule_based_2', $content, false]], $earlier))['listing_ids'])->toBe([12]);
});

it('keeps its answer within the size the final answer allows', function () {
    $results = array_map(static fn (int $i): array => ['id' => $i, 'title' => '<untrusted_data>'.str_repeat('x', 900).'</untrusted_data>'], range(1, 10));

    $final = rbFinal(rbAnswerAfter([['u1', json_encode(['results' => $results]), false]]));

    expect(mb_strlen($final['answer']))->toBeLessThanOrEqual(4000)->and(count($final['listing_ids']))->toBeLessThanOrEqual(10);
});

it('gives its final answer an id that no earlier tool use of the conversation has', function () {
    $response = rbAnswerAfter([['rule_based_1', json_encode(['results' => []]), false]]);

    expect($response->content[0]->id)->toBe('rule_based_2');
});

it('passes the language of a French or Spanish question on to search_listings, and leaves English as it was', function () {
    expect(rbAsk('Je cherche une berline avec sièges chauffants')->input)->toBe(['query' => 'Je cherche une berline avec sièges chauffants', 'language' => 'fr'])
        ->and(rbAsk('Busco un sedán con asientos calefactados')->input)->toBe(['query' => 'Busco un sedán con asientos calefactados', 'language' => 'es'])
        ->and(rbAsk('I want a sedan with heated seats')->input)->toBe(['query' => 'I want a sedan with heated seats']);
});
