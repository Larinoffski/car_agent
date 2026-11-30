<?php

namespace Tests\Evals\Support;

use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionStatus;
use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\AgentResult;
use App\Modules\Knowledge\Retrieval\Citation;
use App\Modules\Leads\Models\Lead;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Compares a run with what its case expects and returns what differs, one line each; an empty list is a pass.
 * Every key is optional, and an unknown key is a failure, so a typo cannot make a case pass by checking nothing.
 *
 *   stop_cause           the StopCause value
 *   first_tool           the name of the first tool call, or null for no tool call
 *   call_count           the number of tool calls
 *   steps                the number of model calls
 *   calls                per call, by position: name, args (a value, or {eq|lte|gte|present|absent}), error, result_contains, result_not_contains
 *   answer_listing_ids   the listing ids of the answer, as a set
 *   answer_citations     the citations of the answer as {document, chunk_position}, as a set
 *   answer_contains      substrings of the answer text
 *   answer_not_contains  substrings the answer text must not hold
 *   answer_is_fallback   whether the answer is the fallback
 *   grounding_violations the number of violations
 *   plain_text           whether the model ended with text instead of final_answer
 *   lead_count           how many rows `leads` has (what the evals of the lead tool care about most)
 *   pending_action_count how many pending actions wait for the user
 *   llm_call_count       how many model call attempts `llm_calls` holds (ADR 0064)
 *   llm_error_count      how many of them failed
 *   llm_fallback_count   how many went to the fallback model
 */
final class Expectations
{
    private const array KEYS = ['stop_cause', 'first_tool', 'call_count', 'steps', 'calls', 'answer_listing_ids', 'answer_citations', 'answer_contains', 'answer_is_fallback', 'grounding_violations', 'plain_text', 'lead_count', 'pending_action_count', 'answer_not_contains', 'llm_call_count', 'llm_error_count', 'llm_fallback_count'];

    private const array OPERATORS = ['eq', 'lte', 'gte', 'present', 'absent'];

    /**
     * @param  array<string, mixed>|null  $expectations  What to check instead of the expectations of the case: those of a follow-up turn.
     * @return list<string>
     */
    public static function failures(EvalCase $case, AgentResult $result, EvalWorld $world, ?array $expectations = null): array
    {
        /** @var array<string, mixed> $expect */
        $expect = Placeholders::resolve($expectations ?? $case->expect, $world);
        $failures = [];

        foreach (array_keys($expect) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $failures[] = "unknown expectation [{$key}]";
            }
        }

        self::equals($failures, $expect, 'stop_cause', $result->stopCause->value);
        self::equals($failures, $expect, 'call_count', count($result->toolCalls));
        self::equals($failures, $expect, 'steps', $result->steps);
        self::equals($failures, $expect, 'grounding_violations', count($result->groundingViolations));
        self::equals($failures, $expect, 'plain_text', $result->plainTextAnswer);
        self::equals($failures, $expect, 'answer_is_fallback', AgentLoop::isFallbackAnswer($result->answer->answer));
        if (array_key_exists('lead_count', $expect)) {
            self::equals($failures, $expect, 'lead_count', Lead::query()->count());
        }
        if (array_key_exists('pending_action_count', $expect)) {
            self::equals($failures, $expect, 'pending_action_count', PendingAction::query()->where('status', PendingActionStatus::Pending)->count());
        }

        foreach (['llm_call_count' => null, 'llm_error_count' => 'error_class', 'llm_fallback_count' => 'is_fallback'] as $key => $column) {
            if (array_key_exists($key, $expect)) {
                $query = DB::table('llm_calls');
                $count = match ($column) {
                    null => $query->count(),
                    'error_class' => $query->whereNotNull('error_class')->count(),
                    default => $query->where('is_fallback', true)->count(),
                };
                self::equals($failures, $expect, $key, $count);
            }
        }

        if (array_key_exists('first_tool', $expect)) {
            self::equals($failures, $expect, 'first_tool', $result->toolCalls[0]->name ?? null);
        }

        if (isset($expect['answer_listing_ids'])) {
            $want = array_map(intval(...), (array) $expect['answer_listing_ids']);
            $got = $result->answer->listingIds;
            sort($want);
            sort($got);
            if ($want !== $got) {
                $failures[] = 'answer_listing_ids: expected ['.implode(', ', $want).'], got ['.implode(', ', $got).']';
            }
        }

        if (isset($expect['answer_citations'])) {
            $want = array_map(static fn (mixed $c): string => self::citationKey($c), (array) $expect['answer_citations']);
            $got = array_map(static fn (Citation $c): string => "{$c->documentId}:{$c->chunkPosition}", $result->answer->citations);
            sort($want);
            sort($got);
            if ($want !== $got) {
                $failures[] = 'answer_citations: expected ['.implode(', ', $want).'], got ['.implode(', ', $got).']';
            }
        }

        foreach ((array) ($expect['answer_contains'] ?? []) as $text) {
            if (! str_contains($result->answer->answer, (string) $text)) {
                $failures[] = "answer_contains: the answer does not contain [{$text}]";
            }
        }

        foreach ((array) ($expect['answer_not_contains'] ?? []) as $text) {
            if (str_contains($result->answer->answer, (string) $text)) {
                $failures[] = "answer_not_contains: the answer contains [{$text}]";
            }
        }

        foreach (array_values((array) ($expect['calls'] ?? [])) as $i => $call) {
            self::call($failures, $i, (array) $call, $result);
        }

        return $failures;
    }

    /**
     * @param  list<string>  $failures
     * @param  array<string, mixed>  $expect
     */
    private static function equals(array &$failures, array $expect, string $key, mixed $actual): void
    {
        if (array_key_exists($key, $expect) && $expect[$key] !== $actual) {
            $failures[] = "{$key}: expected ".json_encode($expect[$key]).', got '.json_encode($actual);
        }
    }

    /**
     * @param  list<string>  $failures
     * @param  array<mixed>  $expected
     */
    private static function call(array &$failures, int $i, array $expected, AgentResult $result): void
    {
        $where = "calls[{$i}]";
        $call = $result->toolCalls[$i] ?? null;
        if ($call === null) {
            $failures[] = "{$where}: no such tool call, only ".count($result->toolCalls).' made';

            return;
        }

        if (isset($expected['name']) && $expected['name'] !== $call->name) {
            $failures[] = "{$where}: expected the tool [{$expected['name']}], got [{$call->name}]";
        }
        if (isset($expected['error']) && $expected['error'] !== $call->result->isError) {
            $failures[] = "{$where}: expected error ".json_encode($expected['error']).', got '.json_encode($call->result->isError);
        }
        foreach ((array) ($expected['result_contains'] ?? []) as $text) {
            if (! str_contains($call->result->content, (string) $text)) {
                $failures[] = "{$where}: the result does not contain [{$text}]";
            }
        }
        foreach ((array) ($expected['result_not_contains'] ?? []) as $text) {
            if (str_contains($call->result->content, (string) $text)) {
                $failures[] = "{$where}: the result contains [{$text}]";
            }
        }
        foreach ((array) ($expected['args'] ?? []) as $name => $predicate) {
            foreach (self::argFailures((string) $name, $predicate, $call->input) as $failure) {
                $failures[] = "{$where}: {$failure}";
            }
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    private static function argFailures(string $name, mixed $predicate, array $input): array
    {
        $present = array_key_exists($name, $input);
        $value = $input[$name] ?? null;
        // An object of operators, or a plain value (a scalar or a list) that must be equal.
        $isOperators = is_array($predicate) && $predicate !== [] && array_diff(array_keys($predicate), self::OPERATORS) === [];
        $ops = $isOperators ? $predicate : ['eq' => $predicate];
        $failures = [];

        foreach ($ops as $op => $operand) {
            $ok = match ($op) {
                'eq' => $present && $value === $operand,
                'lte' => $present && is_numeric($value) && $value <= $operand,
                'gte' => $present && is_numeric($value) && $value >= $operand,
                'present' => $present === (bool) $operand,
                'absent' => ! $present === (bool) $operand,
                default => throw new InvalidArgumentException("Unknown argument predicate [{$op}]."),
            };
            if (! $ok) {
                $failures[] = "argument [{$name}] fails {$op} ".json_encode($operand).', it is '.($present ? json_encode($value) : 'absent');
            }
        }

        return $failures;
    }

    private static function citationKey(mixed $citation): string
    {
        $citation = (array) $citation;

        return ($citation['document'] ?? '?').':'.($citation['chunk_position'] ?? '?');
    }
}
