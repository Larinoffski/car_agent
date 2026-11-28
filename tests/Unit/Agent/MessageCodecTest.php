<?php

use App\Modules\Agent\Conversation\MessageCodec;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolResultBlock;
use App\Shared\Llm\ToolUseBlock;

it('turns every kind of block into JSON and back, unchanged', function () {
    $messages = [
        new Message(Role::User, [new TextBlock('Find me a Camry')]),
        new Message(Role::Assistant, [new TextBlock('Looking.'), new ToolUseBlock('t1', 'search_listings', ['query' => 'camry', 'limit' => 3, 'nested' => ['b' => 1, 'a' => 2]])]),
        new Message(Role::User, [new ToolResultBlock('t1', '{"results":[]}'), new ToolResultBlock('t2', '{"error":"x"}', true)]),
    ];

    foreach ($messages as $message) {
        $decoded = MessageCodec::decode($message->role, MessageCodec::encode($message));

        expect($decoded)->toEqual($message);
    }
});

it('keeps the order of the keys of a tool input, so a replay is byte for byte the same request', function () {
    $message = new Message(Role::Assistant, [new ToolUseBlock('t1', 'x', ['z' => 1, 'a' => 2])]);

    $decoded = MessageCodec::decode($message->role, MessageCodec::encode($message));

    expect(array_keys($decoded->content[0]->input))->toBe(['z', 'a']);
});

it('refuses a block of an unknown type', function () {
    MessageCodec::decode(Role::User, json_encode([['type' => 'image', 'url' => 'x']]));
})->throws(InvalidArgumentException::class);
