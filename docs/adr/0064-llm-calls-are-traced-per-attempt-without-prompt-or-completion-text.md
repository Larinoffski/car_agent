# 0064. LLM calls are traced per attempt in `llm_calls`, without prompt or completion text

## Status

Accepted

## Date

2026-11-29

## Context

A model call is the slowest, the most expensive and the least predictable thing the application does, and until now it left almost no trace: the loop logged one line per run with summed tokens, a failed call lost its usage, and nothing tied a log line to a request. A conversation carries what a user typed, contact details included (ADR 0057), so a trace that stores prompts or completions would copy personal data into a second table with a retention of its own. The `LlmClient` contract has several implementations (the fake, the stand-in, two stubs, later real ones); a trace written inside one of them would have to be written again in each.

## Decision

- One row per model call attempt, retries and failures included, in `llm_calls`: `request_id`, `conversation_id` (nullable, `ON DELETE SET NULL`) and `turn_position`, `purpose` (`agent`, `judge`), `provider`, `model` (the model that answered, or was asked when none did), `is_fallback`, `attempt`, `input_tokens`, `output_tokens`, `cost_micros` (nullable), `latency_ms`, `stop_reason`, `tool_names` (JSON list), `error_class`, `error_message` (only for an `LlmException`, sanitised, at most 200 characters; null for any other failure, whose class name alone is recorded) and `created_at`. Indexes on `created_at`, `conversation_id` and `request_id`.
- **No prompt, no completion, no tool input is stored.** The row says what happened and what it cost, not what was said. A provider's error message can echo part of the request. Only the message of an `LlmException`, whose contract forbids request and response text, is stored or logged, masked (an email address, a run of digits that can be a phone number) and cut; the message of any other throwable (an HTTP client or SDK exception carries a URL and a response snippet) never is: its class name is recorded. `tool_names` keeps at most 20 names of 64 characters. The agent loop logs the class and the sanitised message of a client failure, not the exception object.
- The trace is written by a decorator, `TracingLlmClient`, around whatever the `LlmClient` binding resolves to. It is the inner decorator; `ResilientLlmClient` (ADR 0065) wraps it, so every attempt of a retry is traced with its attempt number and fallback flag. It rethrows a failure unchanged. A trace that cannot be written is logged and the call goes on: tracing never breaks a model call. The insert runs in its own transaction (a savepoint when one is open), so a failed insert cannot poison a caller's transaction. Rows are written as each attempt ends, outside any transaction, so the cost of a run that fails, times out or throws is already there.
- Trace context (request id, conversation, turn position, purpose, attempt, fallback flag, run deadline) is `LlmTraceContext`, a `scoped` binding: per request, flushed by Laravel and Octane after it (ADR 0033). Nothing is static.
- The request id is the middleware `AssignRequestId` on `/api/*` and `/graphql`: a well-formed `X-Request-Id` of the client (1 to 64 characters of letters, digits, `.`, `_`, `-`) or a UUID; it goes into the log context (`Context` facade), the trace context and the response header.
- `php artisan llm:usage` reads the table (`make usage`). `conversations:purge` also deletes rows older than `llm.retention.trace_days` (90 days, not shorter than the 30 days of conversations).

## Alternatives considered

- Store prompts and completions to make debugging easy: copies contact details into another table; rejected. A failing case is reproduced from the conversation, which has its own retention.
- Write the trace inside each `LlmClient` implementation: repeated per implementation and forgotten by the next one; the decorator is the one place.
- One row per run with summed numbers: loses the failed attempts, the retries and the fallback, which are what an on-call engineer asks about.
- OpenTelemetry or another tracing SDK: a new dependency and a collector for a table of a few columns; versions are frozen in this stage.
- Logs only: not queryable for cost, percentiles or the share of fallbacks.
- A foreign key with cascade to `conversations`: the purge would delete the cost history with the conversation; `SET NULL` keeps the numbers and drops the link.

## Consequences

Cost, latency, error rate and fallback share can be asked of the database. The table grows by one row per attempt; the retention bounds it. Only calls that go through the `LlmClient` binding are traced (the judge does; a call made with a client built by hand does not). A row has no link to the text that caused a problem: the request id finds the log lines and the conversation, not the prompt. The latency is measured around the attempt in PHP, not by the provider. `llm:usage` aggregates in SQL (`percentile_disc`), so its memory does not depend on the table size. The `request_id` is a client-supplied correlation label: not unique, free text within its pattern, and kept after the conversation is purged.
