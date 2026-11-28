<?php

use App\Modules\Agent\Conversation\HistoryWindow;
use App\Modules\Agent\Conversation\MessageCodec;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolResultBlock;
use App\Shared\Llm\ToolUseBlock;

/** @return list<Message> Two turns, each: user text, tool use, tool result, final answer, its result. */
function twoTurns(): array
{
    $turn = static fn (string $n): array => [
        new Message(Role::User, [new TextBlock("question {$n}")]),
        new Message(Role::Assistant, [new ToolUseBlock("a{$n}", 'search_listings', ['query' => $n])]),
        new Message(Role::User, [new ToolResultBlock("a{$n}", '{"results":[]}')]),
        new Message(Role::Assistant, [new ToolUseBlock("f{$n}", 'final_answer', ['answer' => "answer {$n}"])]),
        new Message(Role::User, [new ToolResultBlock("f{$n}", 'Answer recorded.')]),
    ];

    return [...$turn('1'), ...$turn('2')];
}

/** @param  list<Message>  $messages */
function charsOf(array $messages): int
{
    return array_sum(array_map(static fn (Message $m): int => strlen(MessageCodec::encode($m)), $messages));
}

it('keeps everything that fits the budget', function () {
    $messages = twoTurns();

    expect((new HistoryWindow(charsOf($messages)))->fit($messages))->toBe($messages);
});

it('drops the oldest turn when the budget is one character short of everything', function () {
    $messages = twoTurns();

    $fitted = (new HistoryWindow(charsOf($messages) - 1))->fit($messages);

    expect($fitted)->toBe(array_slice($messages, 5));
});

it('never starts with a tool result, so a tool use is never split from its result', function () {
    $messages = twoTurns();

    // Every budget between "nothing" and "everything": the window starts at a user message without tool results.
    for ($budget = 0; $budget <= charsOf($messages); $budget += 7) {
        $fitted = (new HistoryWindow($budget))->fit($messages);

        if ($fitted === []) {
            continue;
        }
        expect($fitted[0]->role)->toBe(Role::User)
            ->and($fitted[0]->content[0])->toBeInstanceOf(TextBlock::class)
            ->and(charsOf($fitted))->toBeLessThanOrEqual($budget)
            ->and($fitted)->toBe(array_slice($messages, count($messages) - count($fitted)));
    }
});

it('drops everything when even the newest turn is over the budget', function () {
    $messages = twoTurns();
    $newest = charsOf(array_slice($messages, 5));

    expect((new HistoryWindow($newest - 1))->fit($messages))->toBe([])
        ->and((new HistoryWindow($newest))->fit($messages))->toBe(array_slice($messages, 5));
});

it('treats a text message that follows a turn, such as an action outcome, as a place to start', function () {
    $messages = [...twoTurns(), new Message(Role::User, [new TextBlock('[action outcome] done')])];
    $notice = charsOf([end($messages)]);

    expect((new HistoryWindow($notice))->fit($messages))->toBe([end($messages)]);
});

it('answers an empty history with an empty history', function () {
    expect((new HistoryWindow(100))->fit([]))->toBe([]);
});
