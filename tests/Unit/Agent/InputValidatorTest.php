<?php

use App\Modules\Agent\Tools\InputValidator;

/** @return array<string, mixed> */
function validatorSchema(): array
{
    return [
        'type' => 'object',
        'properties' => [
            'query' => ['type' => 'string', 'minLength' => 1],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
            'fuel_type' => ['type' => 'string', 'enum' => ['gasoline', 'diesel']],
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 2],
        ],
        'required' => ['query'],
        'additionalProperties' => false,
    ];
}

it('accepts input that matches the schema', function () {
    expect((new InputValidator)->errors(validatorSchema(), ['query' => 'camry', 'limit' => 5, 'ids' => [1, 2]]))->toBe([]);
});

it('rejects a missing required property and names it', function () {
    $errors = (new InputValidator)->errors(validatorSchema(), ['limit' => 5]);

    expect($errors)->not->toBe([])
        ->and(implode(' ', $errors))->toContain('query');
});

it('rejects a value out of range and names the property', function () {
    $errors = (new InputValidator)->errors(validatorSchema(), ['query' => 'x', 'limit' => 11]);

    expect(implode(' ', $errors))->toContain('limit');
});

it('rejects a wrong type, an enum miss and an unknown property', function (array $input, string $named) {
    $errors = (new InputValidator)->errors(validatorSchema(), ['query' => 'x', ...$input]);

    expect(implode(' ', $errors))->toContain($named);
})->with([
    'string for integer' => [['limit' => 'five'], 'limit'],
    'float for integer' => [['limit' => 2.5], 'limit'],
    'enum miss' => [['fuel_type' => 'steam'], 'fuel_type'],
    'unknown property' => [['colour' => 'red'], 'colour'],
    'array too short' => [['ids' => [1]], 'ids'],
    'bad array item' => [['ids' => [1, 'b']], 'ids'],
]);

it('treats an empty input as an empty object', function () {
    $schema = ['type' => 'object', 'properties' => new stdClass, 'additionalProperties' => false];

    expect((new InputValidator)->errors($schema, []))->toBe([])
        ->and((new InputValidator)->errors(validatorSchema(), []))->not->toBe([]);
});

it('keeps nested objects as objects', function () {
    $schema = [
        'type' => 'object',
        'properties' => ['citations' => ['type' => 'array', 'items' => [
            'type' => 'object', 'properties' => ['document_id' => ['type' => 'integer']], 'required' => ['document_id'],
        ]]],
    ];

    expect((new InputValidator)->errors($schema, ['citations' => [['document_id' => 3]]]))->toBe([])
        ->and((new InputValidator)->errors($schema, ['citations' => [['document_id' => 'x']]]))->not->toBe([]);
});

it('reports at most a bounded number of errors', function () {
    $schema = ['type' => 'object', 'properties' => new stdClass, 'additionalProperties' => false];
    $input = array_fill_keys(array_map(fn (int $i): string => "p{$i}", range(1, 40)), 1);

    expect(count((new InputValidator)->errors($schema, $input)))->toBeLessThanOrEqual(5);
});
