# 0053. The agent loop is our own code on the LlmClient contract, without an agent framework

## Status

Accepted

## Date

2026-11-28

## Context

The assistant answers questions by calling tools in a loop: ask the model, run the tools it asks for, ask again. ADR 0032 fixed a provider-neutral `LlmClient` (`chat(LlmRequest): LlmResponse`) so that no caller depends on a provider's wire format, and ADR 0022 made the provider a driver chosen by one variable. Agent frameworks exist, but they bring their own message and tool types, their own provider adapters and, usually, state held in objects that outlive a request, which ADR 0033 forbids under Octane. The loop itself is short, and its safety properties (hard limits, what happens when a tool fails, what is checked before an answer leaves) are the part that has to be exact and tested.

## Decision

- The loop is `App\Modules\Agent\Loop\AgentLoop`, written against `LlmClient` and the DTOs of `App\Shared\Llm`. No agent framework package is installed. A provider adapter later maps its wire format to the DTOs and the loop does not change.
- `run($userMessage, $history, $allowedTools, $prior = null)` returns an `AgentResult`: the answer, the transcript of the run, every tool call (name, input, result, error flag, duration), usage totals, the number of steps and a `StopCause`. It does not throw because of what a model or a tool does.
- One step is one model call. When a response holds `tool_use` blocks the loop runs every block, in order, and sends all results back in one user message. It stops when the model answers.
- Three hard limits come from `config/agent.php`: `limits.max_steps` (8), `limits.token_budget` (30000, the sum of input and output tokens of all calls) and `limits.timeout_seconds` (60, wall clock). The token budget is a soft limit: it is compared with the usage only between model calls, after a response, so one call can overshoot it by up to that call's size. The wall clock is checked after each response, before each tool use of a response and after the tools ran. A fourth setting, `limits.max_tool_calls_per_step` (5), caps how many tool uses of one response are run; the excess is answered as not run and the run goes on. Reaching a limit ends the run with its own stop cause (`step_limit`, `token_budget`, `timeout`) and a fixed fallback answer. A response with neither text nor a tool use ends as `empty_response`, also with the fallback. A response cut off by the output limit (`max_tokens`) ends the run as `max_tokens`, and no tool is run from a cut-off call, whose input may be half written. An exception from the `LlmClient` is caught, logged and ends the run as `provider_error`. A limit is checked after a response and before each of its tool uses, so the last step's tools are not run, and a response whose first tool used up the wall clock does not run the rest; an answer that arrives with the call that crossed the budget is accepted, since it is already paid for.
- Every tool use of the last response is answered even when the run stops (as "not run"), so the transcript can be stored and sent again to a provider that requires every tool use to have a result.
- The loop is stateless: everything a run accumulates is in a `RunState` that is created in `run` and dropped with it, so one instance serves any number of runs and nothing leaks between requests of an Octane worker. The `LlmClient` it receives is the scoped binding of ADR 0033.
- The system prompt is one class, `SystemPrompt`, with a `VERSION` constant. It takes no input: nothing a user, a listing or a document says is put into it.

## Alternatives considered

- An agent framework: less code to write, more to learn and pin; its types would become the contract that ADR 0032 keeps provider-neutral, and its limits and failure behaviour would be someone else's defaults.
- A provider's own agent loop (a tool runner of an SDK): ties the loop to that provider, so the second provider means a second loop.
- No limits other than the client's timeout: a model that never stops asking for tools would run until something unrelated failed.
- Throw on a limit: every caller would then need the same try/catch to produce the same fallback.

## Consequences

The loop is about 200 lines that a reader can hold in their head, and each limit and stop cause is pinned by a test. We own the loop's bugs. Features the shapes of ADR 0032 lack (streaming, parallel tool execution, thinking blocks) are visible changes to the contract first. The token budget counts input tokens of every call, which repeat earlier turns, so it bounds cost rather than conversation length, and being soft it does not stop a single call that is itself too large, and its default is a first guess that no measurement against a real model has checked. The wall-clock limit cannot interrupt a single call that hangs: that is the timeout of the real client, which does not exist yet.
