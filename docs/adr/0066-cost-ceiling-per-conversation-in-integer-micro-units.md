# 0066. A cost ceiling per conversation, in integer micro-units, with placeholder prices

## Status

Accepted

## Date

2026-11-29

## Context

A conversation is bounded in turns (ADR 0057) and a run in steps, tokens and time (ADR 0053), but none of that is money: a long conversation with large tool results can cost more than a short one by a factor nobody sees. Money in floats drifts and cannot be summed reliably (ADR 0040 stores prices as integer cents for that reason). No provider is chosen, so there is no real price list.

## Decision

- Cost is an integer number of micro-units of the currency (1 000 000 micro-units = 1 unit), stored in `llm_calls.cost_micros`. It is computed in `LlmPricing` from `config/llm.php` `prices`: per model, the price of a million input and of a million output tokens, in micro-units. `tokens * price` is integer arithmetic, divided by 1 000 000 and rounded half up once, on the total of input and output.
- **The prices in `config/llm.php` are placeholders.** No real price list was consulted; they exist so that the arithmetic, the ceiling and the report can be exercised. They must be replaced when a provider is chosen. The currency is `XXX` for the same reason.
- A model that is not in the table has no cost: `cost_micros` is null, never a guess, and a warning is logged once per request.
- The ceiling is `llm.limits.conversation_cost_micros` (5 000 000, a placeholder), over the summed `cost_micros` of the conversation's traced calls (`LlmCostLedger`, `ConversationCostGuard`). A turn that starts at or above it is refused with **403** and `{"message": ..., "code": "conversation_cost_limit"}` (documented in `openapi/openapi.yaml`): not 429, because waiting does not help and a `Retry-After` would mislead; not 422, because the message is valid. Nothing is run and the conversation is not marked busy. A run that reaches it ends with the new stop cause `cost_limit` and the fallback answer; the check is between model calls, like the other limits, so one call can overshoot the ceiling.
- **Calls without a price count by tokens.** Their cost is unknown, not zero, so they cannot be allowed to bypass the ceiling: the tokens of such calls are summed and compared with `llm.limits.conversation_unpriced_tokens` (500 000); reaching either number counts as the ceiling.
- Rows are written per attempt as it happens (ADR 0064), so the cost of a run that failed or threw is in the sum; the failed attempt itself costs 0 (a priced model) or nothing known (an unpriced one).

## Alternatives considered

- Floats or decimals for cost: rounding drift in sums; integers are exact.
- Cost from the token budget alone: the tokens of different models cost different amounts, and the point is money.
- A per-user or global budget: the MVP has no users; a conversation is the unit that exists. A global ceiling needs a shared counter.
- Treat unknown cost as zero: a missing table entry would disable the limit silently. Treat it as infinite: one typo would refuse every conversation. A token ceiling limits the size, which is what is known.
- Refuse with 429: clients retry and honour `Retry-After`; this refusal is permanent for the conversation.

## Consequences

**Limits of the ceiling.** It is per conversation, not per client: a client can start a new conversation and get a fresh allowance, so the real bound on spend is the ceiling times the number of conversations the chat rate limit lets a client start, and there is no per-client or global cap (that needs a shared counter and an identity, which the MVP does not have). The check runs before a turn and between model calls, never inside one, so one call, retries included (each is a call), can overshoot it. The refusal is an expected 403 and is not reported to the log as an error. A cost that would overflow an integer is recorded as unknown (null) and counts by tokens.

A conversation cannot cost much more than the ceiling plus one call (the check is between calls and a turn's first call is only refused at the start of the turn). The ceiling and the prices must be revisited with a real provider, and the table must list every model that can answer, the fallback model included, or its calls count by tokens. The ceiling reads `llm_calls`, so the retention of the traces (90 days) must not be shorter than that of conversations (30); the purge raises a shorter setting to the conversation retention. A purged conversation's rows lose their link and no longer count for anything. A ceiling of 0 refuses every turn.
