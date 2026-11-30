<?php

namespace Tests\Evals\Support;

use App\Shared\Llm\LlmException;
use App\Shared\Llm\LlmRateLimited;
use App\Shared\Llm\LlmRequestRejected;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmServerError;
use App\Shared\Llm\LlmTransportError;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;
use InvalidArgumentException;

/**
 * A recorded model turn as it is written in a fixture, turned into the LlmResponse that the fake client replays:
 * `{"stop": "tool_use", "usage": [input, output], "content": [{"type": "text", "text": ...}, {"type": "tool_use", "id": ..., "name": ..., "input": {...}}]}`.
 * A turn can instead be a provider failure that the fake client throws: `{"fail": "rate_limited", "retry_after": 2}`, where
 * `fail` is one of rate_limited, server_error, transport_error, request_rejected (the typed failures of App\Shared\Llm).
 */
final class TurnCodec
{
    /** @param  array<mixed>  $turn */
    public static function decode(array $turn): LlmResponse|LlmException
    {
        if (isset($turn['fail'])) {
            return self::failure($turn);
        }

        $stop = is_string($turn['stop'] ?? null) ? StopReason::tryFrom($turn['stop']) : null;
        $usage = $turn['usage'] ?? null;
        if ($stop === null || ! is_array($usage) || ! is_int($usage[0] ?? null) || ! is_int($usage[1] ?? null) || ! is_array($turn['content'] ?? null)) {
            throw new InvalidArgumentException('A turn needs a known [stop], a [usage] of two integers and a [content] list.');
        }

        $blocks = [];
        foreach ($turn['content'] as $block) {
            $blocks[] = match (is_array($block) ? ($block['type'] ?? null) : null) {
                'text' => new TextBlock(is_string($block['text'] ?? null) ? $block['text'] : throw new InvalidArgumentException('A text block needs [text].')),
                'tool_use' => new ToolUseBlock(
                    is_string($block['id'] ?? null) ? $block['id'] : throw new InvalidArgumentException('A tool_use block needs [id].'),
                    is_string($block['name'] ?? null) ? $block['name'] : throw new InvalidArgumentException('A tool_use block needs [name].'),
                    (array) ($block['input'] ?? []),
                ),
                default => throw new InvalidArgumentException('A content block must be of type text or tool_use.'),
            };
        }

        return new LlmResponse($blocks, $stop, new Usage($usage[0], $usage[1]), 'recorded');
    }

    /** @param  array<mixed>  $turn */
    private static function failure(array $turn): LlmException
    {
        $retryAfter = $turn['retry_after'] ?? null;

        return match ($turn['fail']) {
            'rate_limited' => new LlmRateLimited('Recorded failure: rate limited.', is_numeric($retryAfter) ? (float) $retryAfter : null),
            'server_error' => new LlmServerError('Recorded failure: server error.'),
            'transport_error' => new LlmTransportError('Recorded failure: transport error.'),
            'request_rejected' => new LlmRequestRejected('Recorded failure: request rejected.'),
            default => throw new InvalidArgumentException('A [fail] turn must be rate_limited, server_error, transport_error or request_rejected, not ['.(is_scalar($turn['fail']) ? $turn['fail'] : gettype($turn['fail'])).'].'),
        };
    }
}
