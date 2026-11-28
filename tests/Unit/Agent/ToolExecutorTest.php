<?php

use App\Modules\Agent\Tools\InputValidator;
use App\Modules\Agent\Tools\ToolExecutor;
use App\Modules\Agent\Tools\ToolRegistry;
use App\Modules\Agent\Tools\ToolResult;
use App\Shared\Llm\ToolUseBlock;

require_once __DIR__.'/Helpers.php';

function executorFor(StubTool ...$tools): array
{
    $logger = new RecordingLogger;

    return [new ToolExecutor(new ToolRegistry(array_values($tools)), new InputValidator, $logger), $logger];
}

it('exposes the definitions of the allowed tools only, in the order of the allow-list', function () {
    $registry = new ToolRegistry([new StubTool('a'), new StubTool('b'), new StubTool('c')]);

    $definitions = $registry->definitions(['c', 'a']);

    expect(array_map(fn ($d): string => $d->name, $definitions))->toBe(['c', 'a'])
        ->and($definitions[0]->description)->toBe('Stub tool c.')
        ->and($definitions[0]->inputSchema['type'])->toBe('object');
});

it('refuses an allow-list that names an unknown tool', function () {
    (new ToolRegistry([new StubTool('a')]))->definitions(['a', 'ghost']);
})->throws(InvalidArgumentException::class, 'ghost');

it('refuses two tools with one name', function () {
    new ToolRegistry([new StubTool('a'), new StubTool('a')]);
})->throws(InvalidArgumentException::class, 'a');

it('refuses a tool named like the terminal tool, which the loop would intercept and never run', function () {
    new ToolRegistry([new StubTool('final_answer')]);
})->throws(InvalidArgumentException::class, 'final_answer');

it('executes an allowed tool with valid input and records the call', function () {
    $tool = new StubTool('stub');
    [$executor] = executorFor($tool);

    $call = $executor->execute(new ToolUseBlock('t1', 'stub', ['n' => 3]), ['stub']);

    expect($tool->calls)->toBe([['n' => 3]])
        ->and($call->id)->toBe('t1')
        ->and($call->name)->toBe('stub')
        ->and($call->input)->toBe(['n' => 3])
        ->and($call->result->isError)->toBeFalse()
        ->and($call->result->content)->toBe('{"ok":true}')
        ->and($call->durationMs)->toBeInt()->toBeGreaterThanOrEqual(0);
});

it('never executes a tool outside the allow-list and logs the attempt', function () {
    $tool = new StubTool('secret');
    [$executor, $logger] = executorFor($tool, new StubTool('stub'));

    $call = $executor->execute(new ToolUseBlock('t1', 'secret', ['n' => 1]), ['stub']);

    expect($tool->calls)->toBe([])
        ->and($call->result->isError)->toBeTrue()
        ->and($call->result->content)->toContain('secret')->toContain('not available')
        ->and($logger->levels())->toBe(['warning'])
        ->and($logger->records[0]['context'])->toMatchArray(['tool' => 'secret']);
});

it('never executes an unknown tool and logs the attempt', function () {
    [$executor, $logger] = executorFor(new StubTool('stub'));

    $call = $executor->execute(new ToolUseBlock('t1', 'drop_tables', []), ['stub']);

    expect($call->result->isError)->toBeTrue()
        ->and($call->result->content)->toContain('drop_tables')->toContain('not available')
        ->and($logger->levels())->toBe(['warning']);
});

it('answers invalid input with an error result that names what is wrong, without executing', function (array $input, string $named) {
    $tool = new StubTool('stub');
    [$executor, $logger] = executorFor($tool);

    $call = $executor->execute(new ToolUseBlock('t1', 'stub', $input), ['stub']);

    expect($tool->calls)->toBe([])
        ->and($call->result->isError)->toBeTrue()
        ->and($call->result->content)->toContain('Invalid input')->toContain($named)
        ->and($logger->levels())->toBe(['info']);
})->with([
    'missing property' => [[], 'n'],
    'out of range' => [['n' => 11], 'n'],
    'wrong type' => [['n' => 'three'], 'n'],
    'unknown property' => [['n' => 1, 'extra' => true], 'extra'],
]);

it('turns a throwing tool into an error result without leaking the exception message', function () {
    $tool = new StubTool('stub', fn (array $input): ToolResult => throw new RuntimeException('SQLSTATE[08006] password=hunter2'));
    [$executor, $logger] = executorFor($tool);

    $call = $executor->execute(new ToolUseBlock('t1', 'stub', ['n' => 1]), ['stub']);

    expect($call->result->isError)->toBeTrue()
        ->and($call->result->content)->toContain('stub')->toContain('failed')
        ->and($call->result->content)->not->toContain('hunter2')
        ->and($logger->levels())->toBe(['error'])
        ->and($logger->records[0]['context']['exception'])->toBeInstanceOf(RuntimeException::class);
});
