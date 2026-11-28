<?php

namespace App\Modules\Agent\Conversation;

use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolResultBlock;
use App\Shared\Llm\ToolUseBlock;
use InvalidArgumentException;

/**
 * The content blocks of a message as the JSON that is stored with it, and back. The role is a column of its own, so it
 * is not part of the JSON. A message that went through `encode` and `decode` is equal to the original, with the order
 * of the keys of a tool input kept: a stored conversation replays as the exact request the model saw.
 */
final class MessageCodec
{
    public static function encode(Message $message): string
    {
        return json_encode(array_map(static fn (TextBlock|ToolUseBlock|ToolResultBlock $block): array => match (true) {
            $block instanceof TextBlock => ['type' => 'text', 'text' => $block->text],
            $block instanceof ToolUseBlock => ['type' => 'tool_use', 'id' => $block->id, 'name' => $block->name, 'input' => $block->input],
            $block instanceof ToolResultBlock => ['type' => 'tool_result', 'tool_use_id' => $block->toolUseId, 'content' => $block->content, 'is_error' => $block->isError],
        }, $message->content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @throws InvalidArgumentException When the JSON holds a block of a type this class did not write.
     */
    public static function decode(Role $role, string $json): Message
    {
        $blocks = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($blocks)) {
            throw new InvalidArgumentException('The stored content of a message is not a list of blocks.');
        }

        return new Message($role, array_values(array_map(static function (mixed $block): TextBlock|ToolUseBlock|ToolResultBlock {
            if (! is_array($block)) {
                throw new InvalidArgumentException('A stored message holds a block that is not an object.');
            }

            return match ($block['type'] ?? null) {
                'text' => new TextBlock(self::string($block, 'text')),
                'tool_use' => new ToolUseBlock(self::string($block, 'id'), self::string($block, 'name'), self::input($block)),
                'tool_result' => new ToolResultBlock(self::string($block, 'tool_use_id'), self::string($block, 'content'), ($block['is_error'] ?? false) === true),
                default => throw new InvalidArgumentException('A stored message holds a block of an unknown type.'),
            };
        }, $blocks)));
    }

    /** @param  array<mixed>  $block */
    private static function string(array $block, string $key): string
    {
        return is_string($block[$key] ?? null) ? $block[$key] : throw new InvalidArgumentException("A stored block has no text [{$key}].");
    }

    /**
     * @param  array<mixed>  $block
     * @return array<string, mixed>
     */
    private static function input(array $block): array
    {
        $input = $block['input'] ?? null;
        if (! is_array($input)) {
            throw new InvalidArgumentException('A stored tool use has no input.');
        }

        /** @var array<string, mixed> $input */
        return $input;
    }
}
