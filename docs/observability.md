# Observability: tracing the model calls

Every model call is visible, bounded in cost and survives provider failures. Decisions: ADR 0064 (the trace), 0065 (retries, fallback, typed failures), 0066 (cost ceiling), 0067 (the judge, which is traced too). **There is no real model behind any of it yet** (`LLM_PROVIDER=fake`, or the rule-based mock): what was run is the fake client and scripted failures. Nothing here has been seen against a provider, and the prices in `config/llm.php` are placeholders: no real price list was consulted.

## What is recorded

One row in `llm_calls` per model call **attempt**: a retry is a row, a failed attempt is a row, the attempt on the fallback model is a row.

| Column | Meaning |
|---|---|
| `request_id` | the `X-Request-Id` of the request (null for an artisan run); a client-supplied correlation label, see "The request id" |
| `conversation_id`, `turn_position` | the conversation (null after its purge, or when there is none) and the position its turn takes |
| `purpose` | `agent`, or `judge` for `AnswerJudge` |
| `provider`, `model` | `LLM_PROVIDER`, and the model that answered (the model asked, when none did) |
| `is_fallback`, `attempt` | the attempt is on the fallback model; its number, counted across the primary model and the fallback (3 attempts and a fallback: 1, 2, 3, then 4 with `is_fallback`) |
| `input_tokens`, `output_tokens` | from the response; 0 for a failed attempt |
| `cost_micros` | integer micro-units of the currency (1 000 000 = 1 unit); null when the model has no price in `config/llm.php`; 0 for a failed attempt of a priced model |
| `latency_ms` | measured in PHP around the attempt, failed or not |
| `stop_reason` | `end_turn`, `tool_use`, `max_tokens`; null for a failed attempt |
| `tool_names` | JSON list of the tools the model asked for in that response: at most 20 names, each cut to 64 characters (the names come from the model) |
| `error_class`, `error_message` | the short class name of the failure (`LlmServerError`, ...) and, for an `LlmException` only, its message, sanitised and cut to 200 characters; a failure of any other class (an HTTP client or SDK exception) is recorded by class name alone and `error_message` is null |
| `created_at` | when the attempt ended |

**Deliberately not recorded:** the prompt, the completion, the tool inputs and results, the user's message. Conversations hold contact details (ADR 0057); the trace says what happened and what it cost, not what was said. The message of an `LlmException` (whose contract forbids request and response text) is masked (email addresses, digit runs that can be phone numbers) and cut before it is stored or logged; the message of any other throwable is never stored or logged, because an HTTP client or SDK exception carries a URL and a snippet of the response, which can echo what a user typed. Tests seed a run whose messages and provider error contain an email and a phone number and check that neither reaches `llm_calls` or the log.

The cost is computed from the response's model name and the price table; the rounding is half up, once, on the total of input and output. A model missing from the table gets null and one warning per request in the log (`A model call has no price in config/llm.php; its cost is recorded as unknown.`).

## The request id

`/api/*` and `/graphql` take a well-formed `X-Request-Id` (1 to 64 characters of letters, digits, `.`, `_`, `-`) or generate a UUID, and put it into the log context (every log line of the request has `request_id` in its `extra`), the trace context (every `llm_calls` row) and the response header, error responses included. Other routes are not touched. A client value that is too long or has other characters is ignored, not rejected.

**It is a correlation label, not an identifier.** It is not unique: two requests (of one client or of two) can send the same value and share it in `llm_calls` and in the log; a client can put any text the pattern allows into it (it is not authenticated and says nothing about who sent the request); and it stays in `llm_calls` after the conversation is purged, until the trace retention ends. Do not use it to authorise, to bill or to identify a person; the `conversation_id` column is the link to a conversation, and only while the conversation exists.

```sh
curl -si -X POST http://127.0.0.1:8080/api/v1/chat -H 'Content-Type: application/json' -H 'X-Request-Id: demo-req-1' -d '{"message":"family suv"}' | grep -i x-request-id
make artisan CMD="llm:usage"
```

## Decorator order

`SharedServiceProvider` builds the `LlmClient` binding (scoped) as `ResilientLlmClient( TracingLlmClient( implementation ) )`. The outer one retries and switches to the fallback model (ADR 0065) and tells the inner one, through the scoped `LlmTraceContext`, which attempt this is; the inner one writes the row. The trace of a fake or a stand-in client is written like any other.

## Reading it: `llm:usage`

```sh
make usage                                    # everything
make usage ARGS="--since='2 days ago'"        # anything Carbon parses
make usage ARGS="--conversation=<public id>"
```

It prints, per model and purpose and in total: calls (attempts), errors and their share, input and output tokens, cost in micro-units, calls with an unknown price (not in the cost), the share of attempts on the fallback model, and the p50 and p95 latency (nearest rank, in milliseconds). The statistics are computed by the database in one grouped statement (`grouping sets`, `percentile_disc` for the nearest-rank p50 and p95), so memory does not grow with the table. The output depends only on the rows selected.

A real run on the local stack (one request through nginx with `LLM_PROVIDER=fake`, which answers a fixed text and reports no tokens; the price of `default` is a placeholder):

```
+---------+---------+-------+--------+---------+--------------+---------------+--------------------+----------------+------------+--------+--------+
| Model   | Purpose | Calls | Errors | Error % | Input tokens | Output tokens | Cost (micro-units) | Unpriced calls | Fallback % | p50 ms | p95 ms |
+---------+---------+-------+--------+---------+--------------+---------------+--------------------+----------------+------------+--------+--------+
| default | agent   | 1     | 0      | 0.0     | 0            | 0             | 0                  | 0              | 0.0        | 0      | 0      |
| total   |         | 1     | 0      | 0.0     | 0            | 0             | 0                  | 0              | 0.0        | 0      | 0      |
+---------+---------+-------+--------+---------+--------------+---------------+--------------------+----------------+------------+--------+--------+
```

## Example queries

```sql
-- Failed attempts and the models that failed, last day
select model, error_class, count(*) from llm_calls
where error_class is not null and created_at > now() - interval '1 day' group by 1, 2 order by 3 desc;

-- Requests that needed a retry or the fallback (one request, several attempts)
select request_id, count(*) as attempts, bool_or(is_fallback) as used_fallback
from llm_calls where request_id is not null group by request_id having count(*) > 1 order by attempts desc limit 20;

-- Cost of each conversation, most expensive first; calls without a price counted apart
select conversation_id, sum(cost_micros) as cost_micros, count(*) filter (where cost_micros is null) as unpriced_calls
from llm_calls where conversation_id is not null group by 1 order by 2 desc nulls last limit 20;

-- Slowest successful calls
select request_id, model, latency_ms, input_tokens, output_tokens from llm_calls
where error_class is null order by latency_ms desc limit 10;

-- Everything one request did
select attempt, is_fallback, model, stop_reason, error_class, latency_ms, cost_micros from llm_calls where request_id = 'demo-req-1' order by id;
```

## Logs

Every environment logs to stderr (`LOG_CHANNEL=stderr`). The format is chosen by `LOG_FORMAT` (ADR 0073): `json`, one object per line, or `line`, Monolog's readable line; any other value fails loudly when the configuration is loaded. Unset, it is `json` in `staging` and `production` and `line` everywhere else, so a developer's terminal stays readable and a deployed log platform gets fields. To see the JSON on the local stack without restarting it, override the variable for one process: `docker exec -e LOG_FORMAT=json car_agent-app-1 php artisan <command>`.

A JSON line carries `timestamp`, `level`, `message`, `environment`; `request_id` when the request has one (`/api/*` and `/graphql`, above); `conversation_id` when the request or run looked up or created a conversation (the first 16 hex characters of the SHA-256 of the conversation's public id, never the public id itself); `context` and `extra` for the rest; and, for an exception, an `exception` object with `class`, `message`, `code`, `file` (with the line) and a `trace` list (`file:line` strings, no argument values). The `message` of an exception, and of each `previous`, is not the raw text: it is the sanitised message for an `LlmException` or a payload-free event exception, and otherwise the short class name with the code or SQLSTATE (`LlmErrorText::of`, `FailureText::of`), because a raw message can hold SQL bindings, user text or a provider response. A string longer than 4096 characters is cut with a `[truncated N chars]` marker, and a failure inside the formatter writes a fixed minimal JSON line instead of throwing. Only ids go into the log context, never message text or contact details (see "Deliberately not recorded"); a test checks that the contact details of a chat message appear in no line of the request. The context is the Context facade, which is scoped per request: under Octane one request's ids do not reach the next one.

The conversation's public id is its credential (ADR 0057), so the raw id never enters a log line, the log Context or a queued job payload (`failed_jobs`). To find the lines of one conversation, compute the value from its public id and search for it: `printf '%s' <public id> | sha256sum | cut -c1-16` (the same as `substr(hash('sha256', $publicId), 0, 16)`, `Conversation::logId()`). The log store still needs access control, but reading it does not let anyone continue a conversation.

Two lines produced on the local stack with `LOG_FORMAT=json` set for that one process (`docker exec -e LOG_FORMAT=json car_agent-app-1 ...`). The first is a real record of `php artisan listings:embed --sync`, which has no request. The second was emitted by a script that put a request id and a conversation id into the context and logged an exception, to show those fields (the trace of a script has no frames; in a request it is a list of `file:line` strings):

```json
{"timestamp":"2026-11-30T04:26:30.291+00:00","level":"info","message":"Listings embedded.","environment":"local","context":{"embedded":0,"unchanged":200,"empty":0,"skipped":0}}
{"timestamp":"2026-11-30T04:26:37.525+00:00","level":"error","message":"Example failure.","environment":"local","request_id":"verify-1","conversation_id":"6aba70951cf1ff20","exception":{"class":"RuntimeException","message":"RuntimeException","code":0,"file":"Command line code:1"},"context":{"stop_cause":"provider_error"}}
```

## Limits and retention

- **Cost ceiling:** `llm.limits.conversation_cost_micros` (placeholder 5 000 000); a turn that starts at or above it is refused with 403 `conversation_cost_limit` (an expected answer, not logged as an error); a run that reaches it ends with `cost_limit`. Calls without a price count by tokens against `llm.limits.conversation_unpriced_tokens` (500 000).
- **Limits of the ceiling:** it is per conversation. A client can start a new conversation and get a fresh allowance, so the real bound on spend is the ceiling times however many conversations the chat rate limit lets one client start; there is no per-client or global cap. The check runs before a turn and between model calls, never inside a call, so one call (and its retries, each of which is a call) can overshoot the ceiling.
- **Retention:** `conversations:purge` (scheduled daily) deletes rows older than `llm.retention.trace_days` (90 days), whatever their conversation. The rule: the ceiling reads these rows, so the trace retention must not be shorter than the conversation retention (30 days); `conversations:purge` raises a shorter `llm.retention.trace_days` to the conversation retention (and to a longer `--days`).
- Only calls through the `LlmClient` binding are traced. A client built by hand is not.
- The table has no partitioning; `llm:usage` aggregates in SQL, but a scan of millions of rows is still a scan.
- Latency is the application's view (it includes the network), not the provider's.
- There is no metric export, no dashboard and no alerting; the table and the log are the interface. No OpenTelemetry or tracing SDK (versions are frozen in this stage).
- **Retries sleep inside the worker.** The waits are `sleep` calls in the PHP process that serves the request; under Octane a worker is blocked for them and serves nothing else. They are bounded: the retries of an agent run stop at its wall-clock limit (`agent.limits.timeout_seconds`), those of the judge at `agent.judge.timeout_seconds` (30), and each wait is at most `llm.retry.max_delay_ms` (8000) in at most `llm.retry.max_attempts` (at most 10) attempts. When the next wait does not fit before the deadline, the remaining retries are skipped and the fallback model gets its one attempt at once. A single call that hangs is the real client's own timeout to cut, and no real client exists.
