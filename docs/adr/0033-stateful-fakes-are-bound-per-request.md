# 0033. Stateful fakes are bound per request

## Status

Accepted

## Date

2026-11-27

## Context

The application runs under php-fpm and under Octane (ADR 0022), where one worker serves many requests and singletons live across them. The fake LLM client holds a scripted response queue and the requests it received; the RabbitMQ event bus holds an open connection. A singleton would carry either from one request into the next.

## Decision

- Implementations that hold state are registered with `scoped()` in `App\Shared\SharedServiceProvider`: `FakeLlmClient` (and `LlmClient` resolving to it) and `EventBus`. Laravel flushes scoped instances at the end of every request, queue job and Octane request, so each starts clean.
- Stateless implementations (`VectorStore`, `Embedder`, the stubs) are singletons.
- A test primes the fake with `app(FakeLlmClient::class)->push(...)` and reads `requests()`; both calls reach the same instance for the duration of the test.

## Alternatives considered

- Singleton for everything: a scripted queue leaks between requests in a long-lived worker.
- Transient bindings: a primed fake would not be the instance the code under test resolves.

## Consequences

State cannot survive a request, so a worker never serves a scripted response left by an earlier request. Code that needs the fake to persist beyond a request has to hold it itself. A scoped instance is resolved again after each flush, so the RabbitMQ connection is reopened per request or job; a long-lived relay command reuses it until the command ends.
