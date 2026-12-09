<?php

use App\Modules\Agent\Answer\FinalAnswerSchema;
use App\Modules\Agent\Answer\Grounding;
use App\Modules\Agent\Answer\PriorGrounding;
use App\Modules\Agent\Tools\InputValidator;
use App\Modules\Agent\Tools\ToolCall;
use App\Modules\Agent\Tools\ToolResult;
use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Retrieval\Citation;

function groundingCitation(int $documentId, int $position = 0): Citation
{
    return new Citation($documentId, "Document {$documentId}", 1, DocumentTopic::Warranty, $position, 0, 100, str_repeat('a', 64));
}

/**
 * @param  list<int>  $listingIds
 * @param  list<Citation>  $citations
 */
function groundingCall(string $name, array $listingIds = [], array $citations = [], bool $error = false): ToolCall
{
    $result = $error ? ToolResult::error('boom') : ToolResult::ok('{}', $listingIds, $citations);

    return new ToolCall('id-'.$name, $name, [], $result, 1);
}

// The schema of the final answer

it('defines final_answer as a tool whose schema accepts a full answer and a bare one', function () {
    $definition = FinalAnswerSchema::definition();
    $validator = new InputValidator;

    expect($definition->name)->toBe('final_answer')
        ->and($definition->description)->not->toBe('')
        ->and($validator->errors($definition->inputSchema, ['answer' => 'Hello.']))->toBe([])
        ->and($validator->errors($definition->inputSchema, [
            'answer' => 'The Camry.',
            'listing_ids' => [1, 2],
            'citations' => [['document_id' => 5, 'chunk_position' => 0]],
            'follow_up_questions' => ['What is your budget?'],
        ]))->toBe([]);
});

it('rejects an answer that breaks the schema', function (array $input, string $named) {
    $errors = (new InputValidator)->errors(FinalAnswerSchema::definition()->inputSchema, $input);

    expect(implode(' ', $errors))->toContain($named);
})->with([
    'no answer' => [['listing_ids' => [1]], 'answer'],
    'empty answer' => [['answer' => ''], 'answer'],
    'answer too long' => [['answer' => str_repeat('a', 4001)], 'answer'],
    'ids not integers' => [['answer' => 'x', 'listing_ids' => ['a']], 'listing_ids'],
    'too many ids' => [['answer' => 'x', 'listing_ids' => range(1, 11)], 'listing_ids'],
    'citation without chunk' => [['answer' => 'x', 'citations' => [['document_id' => 5]]], 'citations'],
    'too many citations' => [['answer' => 'x', 'citations' => array_fill(0, 6, ['document_id' => 5, 'chunk_position' => 0])], 'citations'],
    'too many questions' => [['answer' => 'x', 'follow_up_questions' => ['a', 'b', 'c', 'd']], 'follow_up_questions'],
    'unknown property' => [['answer' => 'x', 'confidence' => 1], 'confidence'],
]);

// Grounding

it('keeps what the tools returned and reports nothing', function () {
    $citation = groundingCitation(5, 2);
    $calls = [groundingCall('search_listings', [1, 2, 3]), groundingCall('search_docs', [], [$citation])];

    $result = (new Grounding)->apply([
        'answer' => 'Take listing 2.', 'listing_ids' => [2, 1],
        'citations' => [['document_id' => 5, 'chunk_position' => 2]], 'follow_up_questions' => ['Budget?'],
    ], $calls);

    expect($result->violations)->toBe([])
        ->and($result->answer->answer)->toBe('Take listing 2.')
        ->and($result->answer->listingIds)->toBe([2, 1])
        ->and($result->answer->citations)->toBe([$citation])
        ->and($result->answer->followUpQuestions)->toBe(['Budget?']);
});

it('drops a listing id that no tool of the run returned and records the violation', function () {
    $result = (new Grounding)->apply(['answer' => 'x', 'listing_ids' => [1, 999, 2]], [groundingCall('search_listings', [1, 2])]);

    expect($result->answer->listingIds)->toBe([1, 2])
        ->and($result->violations)->toHaveCount(1)
        ->and($result->violations[0])->toContain('999');
});

it('counts the ids of get_listing and compare_listings as seen', function () {
    $calls = [groundingCall('get_listing', [7]), groundingCall('compare_listings', [8, 9])];

    $result = (new Grounding)->apply(['answer' => 'x', 'listing_ids' => [7, 8, 9]], $calls);

    expect($result->answer->listingIds)->toBe([7, 8, 9])->and($result->violations)->toBe([]);
});

it('ignores the ids of a call that failed', function () {
    $result = (new Grounding)->apply(['answer' => 'x', 'listing_ids' => [1]], [new ToolCall('t', 'search_listings', [], new ToolResult('{}', true, [1]), 1)]);

    expect($result->answer->listingIds)->toBe([])->and($result->violations)->toHaveCount(1);
});

it('lists a listing id once', function () {
    $result = (new Grounding)->apply(['answer' => 'x', 'listing_ids' => [1, 1, 2, 1]], [groundingCall('search_listings', [1, 2])]);

    expect($result->answer->listingIds)->toBe([1, 2])->and($result->violations)->toBe([]);
});

it('drops a citation that matches no passage returned in the run and records the violation', function (int $document, int $chunk) {
    $calls = [groundingCall('search_docs', [], [groundingCitation(5, 2)])];

    $result = (new Grounding)->apply(['answer' => 'x', 'citations' => [['document_id' => $document, 'chunk_position' => $chunk]]], $calls);

    expect($result->answer->citations)->toBe([])
        ->and($result->violations)->toHaveCount(1)
        ->and($result->violations[0])->toContain("document {$document}")->toContain("chunk {$chunk}");
})->with([
    'unknown document' => [6, 2],
    'known document, other chunk' => [5, 3],
]);

it('replaces a citation of the model with the one the tool returned', function () {
    $citation = groundingCitation(5, 2);

    $result = (new Grounding)->apply(['answer' => 'x', 'citations' => [['document_id' => 5, 'chunk_position' => 2], ['document_id' => 5, 'chunk_position' => 2]]], [groundingCall('search_docs', [], [$citation])]);

    expect($result->answer->citations)->toBe([$citation])->and($result->violations)->toBe([]);
});

it('defaults the optional parts of the answer to empty', function () {
    $result = (new Grounding)->apply(['answer' => 'Hello.'], []);

    expect($result->answer->listingIds)->toBe([])
        ->and($result->answer->citations)->toBe([])
        ->and($result->answer->followUpQuestions)->toBe([])
        ->and($result->violations)->toBe([]);
});

// Grounding across the turns of a conversation

it('builds the prior grounding from the successful tool calls only', function () {
    $citation = groundingCitation(5, 2);

    $prior = PriorGrounding::fromToolCalls([
        groundingCall('search_listings', [1, 2]),
        groundingCall('search_docs', [], [$citation]),
        groundingCall('get_listing', [3], [], error: true),
    ]);

    expect($prior->listingIds)->toBe([1, 2])->and($prior->citations)->toBe([$citation]);
});

it('keeps an id and a citation that earlier turns returned, and still drops what no turn returned', function () {
    $citation = groundingCitation(5, 2);
    $prior = PriorGrounding::fromToolCalls([groundingCall('search_listings', [41, 42]), groundingCall('search_docs', [], [$citation])]);

    $result = (new Grounding)->apply([
        'answer' => 'x', 'listing_ids' => [42, 43, 7], 'citations' => [['document_id' => 5, 'chunk_position' => 2], ['document_id' => 6, 'chunk_position' => 0]],
    ], [groundingCall('search_listings', [7])], $prior);

    expect($result->answer->listingIds)->toBe([42, 7])
        ->and($result->answer->citations)->toBe([$citation])
        ->and($result->violations)->toHaveCount(2)
        ->and($result->violations[0])->toContain('43')
        ->and($result->violations[1])->toContain('document 6');
});
