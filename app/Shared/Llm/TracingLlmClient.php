<?php

namespace App\Shared\Llm;

use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes one `llm_calls` row for every attempt of the client it wraps, the failed ones too, as it happens (ADR 0064).
 * Because a row is written per attempt and not per run, the cost of a run that fails, times out or throws is already
 * in the table.
 *
 * Decorator order (ADR 0065): ResilientLlmClient wraps this class, so each retry and the fallback attempt pass through
 * it and are traced with their own attempt number and fallback flag, which ResilientLlmClient puts in the context.
 *
 * What is stored is metadata only: no prompt, no completion, no tool input. The failure is rethrown unchanged. A trace
 * that cannot be written is logged and the call goes on: tracing must never break the model call. The insert runs in
 * a transaction of its own (a savepoint when a transaction is open), so a failed insert cannot poison the caller's.
 */
final readonly class TracingLlmClient implements LlmClient
{
    public function __construct(
        private LlmClient $inner,
        private LlmPricing $pricing,
        private LlmTraceContext $context,
        private LoggerInterface $logger,
        private string $provider,
    ) {}

    public function chat(LlmRequest $request): LlmResponse
    {
        $started = hrtime(true);

        try {
            $response = $this->inner->chat($request);
        } catch (Throwable $e) {
            $this->record($request->model, $started, new Usage(0, 0), null, [], $e);

            throw $e;
        }

        $tools = [];
        foreach ($response->content as $block) {
            if ($block instanceof ToolUseBlock) {
                $tools[] = $block->name;
            }
        }
        $this->record($response->model, $started, $response->usage, $response->stopReason, $tools, null);

        return $response;
    }

    /** @param  list<string>  $tools */
    private function record(string $model, int $started, Usage $usage, ?StopReason $stop, array $tools, ?Throwable $failure): void
    {
        try {
            $cost = $this->pricing->cost($model, $usage);
            if ($cost === null && ! isset($this->context->unpricedWarned[$model])) {
                $this->context->unpricedWarned[$model] = true;
                $this->logger->warning('A model call has no price in config/llm.php; its cost is recorded as unknown.', ['model' => $model]);
            }

            $row = [
                'request_id' => $this->context->requestId,
                'conversation_id' => $this->context->conversationId,
                'turn_position' => $this->context->turnPosition,
                'purpose' => $this->context->purpose,
                'provider' => $this->provider,
                'model' => $model,
                'is_fallback' => $this->context->fallback,
                'attempt' => $this->context->attempt,
                'input_tokens' => $usage->inputTokens,
                'output_tokens' => $usage->outputTokens,
                'cost_micros' => $cost,
                'latency_ms' => intdiv(hrtime(true) - $started, 1_000_000),
                'stop_reason' => $stop?->value,
                'tool_names' => json_encode($tools, JSON_THROW_ON_ERROR),
                'error_class' => $failure === null ? null : mb_substr(class_basename($failure), 0, 64),
                'error_message' => $failure === null ? null : LlmErrorText::sanitise($failure->getMessage()),
            ];

            DB::transaction(static fn (): bool => DB::table('llm_calls')->insert($row));
        } catch (Throwable $e) {
            // The message of a QueryException holds the bound values; the sanitised one is enough to find the cause.
            $this->logger->error('The trace of a model call could not be written.', ['exception' => $e::class, 'error' => LlmErrorText::sanitise($e->getMessage())]);
        }
    }
}
