<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Retrieval\GoldenSet;

/** Writes a golden set file with the given questions and returns its path. */
function knowledgeGoldenFile(array $questions): string
{
    $path = tempnam(sys_get_temp_dir(), 'golden');
    file_put_contents($path, json_encode(['queries' => $questions], JSON_THROW_ON_ERROR));

    return $path;
}

/** @return array<string, mixed> */
function knowledgeGoldenEntry(array $override = []): array
{
    return [
        'id' => 'fact-warranty-1', 'class' => 'fact', 'question' => 'How long is the powertrain warranty?', 'filters' => ['dealer_id' => 5],
        'relevant' => ['dealer_id' => 5, 'topic' => 'warranty', 'contains' => ['covered for 84 months']],
        ...$override,
    ];
}

it('loads a valid file', function () {
    $set = GoldenSet::load(knowledgeGoldenFile([knowledgeGoldenEntry(), knowledgeGoldenEntry(['id' => 'two', 'class' => 'boundary', 'filters' => ['topic' => 'financing'], 'relevant' => ['contains' => ['a', 'b']]])]));

    expect($set->questions)->toHaveCount(2)
        ->and($set->questions[0]->id)->toBe('fact-warranty-1')
        ->and($set->questions[0]->class)->toBe('fact')
        ->and($set->questions[0]->question)->toBe('How long is the powertrain warranty?')
        ->and($set->questions[0]->dealerId)->toBe(5)
        ->and($set->questions[0]->topic)->toBeNull()
        ->and($set->questions[0]->rule->dealerId)->toBe(5)
        ->and($set->questions[0]->rule->topic)->toBe(DocumentTopic::Warranty)
        ->and($set->questions[0]->rule->contains)->toBe(['covered for 84 months'])
        ->and($set->questions[1]->topic)->toBe(DocumentTopic::Financing)
        ->and($set->questions[1]->rule->dealerId)->toBeNull()
        ->and($set->questions[1]->rule->contains)->toBe(['a', 'b']);
});

it('rejects a file that is missing, not JSON, or has no questions', function () {
    GoldenSet::load('/nonexistent/golden.json');
})->throws(InvalidArgumentException::class, 'Cannot read the golden set file');

it('rejects a file that is not valid JSON', function () {
    $path = tempnam(sys_get_temp_dir(), 'golden');
    file_put_contents($path, '{nope');

    GoldenSet::load($path);
})->throws(InvalidArgumentException::class, 'not valid JSON');

it('rejects a file without questions', function () {
    GoldenSet::load(knowledgeGoldenFile([]));
})->throws(InvalidArgumentException::class, 'non-empty list [queries]');

it('rejects an invalid question', function (array $override, string $message) {
    expect(fn () => GoldenSet::load(knowledgeGoldenFile([knowledgeGoldenEntry($override)])))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'bad id' => [['id' => 'Has Spaces'], 'id must be a string of a-z, 0-9 and hyphens'],
    'unknown class' => [['class' => 'trivia'], 'class must be one of fact, paraphrase, filtered, boundary'],
    'blank question' => [['question' => '  '], 'question must be a non-empty string'],
    'question too long' => [['question' => str_repeat('a', 201)], 'at most 200 characters'],
    'unknown filter' => [['filters' => ['colour' => 'red']], 'filter [colour] is not a known filter'],
    'bad dealer filter' => [['filters' => ['dealer_id' => 'five']], 'filter [dealer_id]'],
    'bad topic filter' => [['filters' => ['topic' => 'gossip']], 'filter [topic]'],
    'no relevant' => [['relevant' => []], 'relevant must be an object'],
    'no contains' => [['relevant' => ['dealer_id' => 5]], 'contains must be a non-empty list of non-empty strings'],
    'blank contains' => [['relevant' => ['contains' => ['']]], 'contains must be a non-empty list of non-empty strings'],
    'unknown rule key' => [['relevant' => ['contains' => ['x'], 'colour' => 'red']], 'rule key [colour]'],
    'bad rule topic' => [['relevant' => ['topic' => 'gossip', 'contains' => ['x']]], 'rule topic [gossip]'],
    'bad rule dealer' => [['relevant' => ['dealer_id' => 0, 'contains' => ['x']]], 'rule dealer_id'],
]);

it('names the offending question in the message', function () {
    expect(fn () => GoldenSet::load(knowledgeGoldenFile([knowledgeGoldenEntry(['class' => 'trivia'])])))
        ->toThrow(InvalidArgumentException::class, '[fact-warranty-1]');
});

it('rejects a duplicate id', function () {
    GoldenSet::load(knowledgeGoldenFile([knowledgeGoldenEntry(), knowledgeGoldenEntry()]));
})->throws(InvalidArgumentException::class, 'duplicate id');
