# 0065. Retries with backoff, then one fallback model, on typed provider failures

## Status

Accepted

## Date

2026-11-29

## Context

Providers fail in ways that pass (rate limits, overloads, dropped connections) and in ways that do not (a rejected request, a bad key). The agent loop already guarantees that nothing a model does makes `run` throw (ADR 0053), but a single failed call ended the run with `provider_error` even when the next attempt would have worked. The adapters do not exist yet, so the failures cannot be taken from a real SDK; the contract has to say what an adapter must map them to.

## Decision

- Four provider-neutral failures in `App\Shared\Llm`, all `LlmException`: `LlmRateLimited` (429-like, with an optional `retryAfterSeconds`), `LlmServerError` (5xx-like), `LlmTransportError` (connection, DNS, TLS, timeout) are retryable; `LlmRequestRejected` (4xx-like: bad request, authentication) is not. The stubs `AnthropicLlmClient` and `OpenAiLlmClient` and the `LlmClient` docblock say that a real adapter must throw these. `FakeLlmClient` takes a `Throwable` as a queue item and throws it, and the eval fixtures can record `{"fail": "rate_limited"}`.
- `ResilientLlmClient` retries a retryable failure up to `llm.retry.max_attempts` attempts in all (3), waiting between attempts the provider's retry-after when it is a finite positive number (capped at `llm.retry.max_delay_ms`, 8000; NAN, INF, zero and negative values are not trusted and replaced by the computed backoff), otherwise `base * 2^(n-1)` (`llm.retry.base_delay_ms`, 500) capped the same and spread by jitter between half and the whole of it. When the attempts are used up it makes one attempt on `llm.fallback_model` and then gives up with the last failure. A failure that is not retryable, and an exception that is not an `LlmException`, is thrown at once, with no retry and no fallback. An empty fallback model, or one equal to the requested model, means no fallback.
- The sleep, the clock and the jitter come from `LlmClock` (`SystemLlmClock`; `FakeLlmClock` in the tests, which records the sleeps and never waits).
- **Decorator order:** `ResilientLlmClient( TracingLlmClient( implementation ) )`, built in `SharedServiceProvider`. The outer one puts the attempt number (counted across the primary model and the fallback) and the fallback flag in the `LlmTraceContext` before every attempt; the inner one writes a row per attempt with them.
- **The retry budget fits the run.** `AgentLoop::run` sets `LlmTraceContext::$deadline` to now plus `agent.limits.timeout_seconds` on the same clock and clears it at the end. A wait that would end at or after the deadline is not started and the remaining retries are skipped: if the deadline has not passed yet, the one attempt on the fallback model follows at once (it needs no wait; its attempt number is the number of the attempts made plus one); if the deadline has passed, the last failure is thrown and nothing more is tried. The same holds for the fallback after the last retry. A single call that hangs is still the real client's own timeout to cut.
- **Settings are validated** when `LlmRetrySettings` is built: `max_attempts` from 1 to 10, delays finite and not negative, `max_delay_ms` not below `base_delay_ms`; otherwise an `InvalidArgumentException` names the setting.
- The loop's guarantee stays: after the retries and the fallback are used up the run ends with `provider_error` and the fallback answer.

## Alternatives considered

- Retry inside each adapter: repeated, and the trace would see one call instead of the attempts.
- Retry outside the tracing decorator: one trace row for several attempts; the attempt number and the fallback flag would be lost.
- Retry on every exception: a bug or a bad request would be paid for several times and would hide.
- A circuit breaker: needs state shared between requests and workers; the MVP has no such store, and the case it protects against (a provider that is down for minutes) is covered, crudely, by the bounded attempts.
- Retrying the fallback model as well: a second backoff cycle inside the run's time budget; one attempt keeps the worst case predictable.
- Using the loop's own `hrtime` for the deadline: the retry wait could not be tested without really waiting; the deadline is on `LlmClock`, the loop's own timeout check keeps using `hrtime`.

## Consequences

**The waits sleep inside the worker** (`SystemLlmClock::sleep`, `usleep`): under Octane a worker serves nothing else while it waits. They are bounded: each wait by `llm.retry.max_delay_ms`, the number of attempts by `llm.retry.max_attempts` (at most 10), and the total by the run's deadline (`agent.limits.timeout_seconds`) for an agent call and by `agent.judge.timeout_seconds` (30) for the judge's call, which has no run around it and sets a deadline of its own.

A transient failure costs a delay and a trace row instead of a failed turn; a provider outage costs `max_attempts + 1` calls and up to the sum of the waits (0.5 + 1 s at the defaults, with jitter) before `provider_error`. The worst case of one run grows with the number of model calls, each of which may retry, but never past the run's wall-clock limit. The mapping from a real SDK to the four failures is the adapter's job and is untested until an adapter exists; nothing here has run against a provider. The loop's own wall-clock check uses `hrtime`, the retry deadline uses `LlmClock`; they agree under the real clock and are separate under a fake one.
