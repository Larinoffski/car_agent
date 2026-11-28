# 0057. Conversations are stored as turns with the transcript, and the UUID is the only credential

## Status

Accepted

## Date

2026-11-28

## Context

The agent loop (ADR 0053) is stateless: a caller passes the history and gets back a transcript. A chat API has to keep the transcript between requests, replay it exactly (the model must see what it saw), rebuild the grounding of earlier turns (ADR 0055) from what the tools returned, and keep two simultaneous requests for one conversation from mixing their messages. The API has no authentication (ADR 0037), so something has to say which conversation a client may continue.

## Decision

- Four tables in the `Agent` module: `conversations` (bigint `id`, `public_id` UUID), `conversation_turns` (one row per run: the user message, the grounded answer as JSON, stop cause, steps, tokens), `conversation_messages` (the transcript: role, content blocks as JSON, `position` unique per conversation, `turn_id` null for a message that belongs to no run) and `conversation_tool_calls` (tool use id, name, input, result text, error flag, listing ids and citations of the result, duration). Every foreign key is indexed: the composite unique `(conversation_id, position)` leads with `conversation_id`, `turn_id` has its own index.
- Message content and tool input are `json`, not `jsonb`: jsonb reorders object keys, and a replay has to be the request the model saw. The blocks are written and read by one class, `MessageCodec`.
- A turn is two short transactions around the run, with a busy marker between them. `conversations` has `busy_token` (random, known only to the request that set it) and `busy_until`. Transaction A locks the conversation row (`SELECT ... FOR UPDATE`), refuses if the marker is set and `busy_until` is in the future, sets a new token and `busy_until = now + agent.chat.busy_ceiling_seconds` (120, which must exceed `agent.limits.timeout_seconds`, 60), loads the history and the stored tool calls, and commits. The agent run happens with no transaction open. Transaction B locks the row again, checks that `busy_token` is still the one this request set, stores the turn, its messages and its tool calls (positions are taken from what is stored at that moment), proposes the actions, clears the marker and commits. A request that finds the conversation busy gets `409` with `Retry-After` (`agent.chat.busy_retry_after_seconds`, 5) at once, as JSON; a confirmation or a decline of an action does the same, so an action outcome can never land in the middle of a run: the client retries. A run that failed (provider error, a limit) is stored with its stop cause. An exception clears the marker (a compare-and-clear on the token) and stores nothing; the cost of a run that threw is not recorded, because the result is gone with the exception (the loop logged the usage when it finished). A process that dies leaves the marker, which stops counting when `busy_until` passes. If a run outlives the ceiling and another request takes the conversation over, the late one finds a different token in transaction B, stores nothing and answers `409` with a message that says so.
- The history sent to the model is bounded by characters (`agent.chat.history_max_chars`, 60000): the most recent messages whose stored JSON adds up to the budget, starting at a user message that holds text, so a tool use is never separated from its result. The grounding of a later turn is built from all stored tool calls of the conversation, not only from the messages inside the window.
- `public_id` is a random UUID (version 4, 122 random bits). It is the only credential of a conversation in the MVP: whoever holds it can read and continue the conversation and confirm its pending actions. An unknown id and a malformed id both answer 404 with the same body, so the API does not say whether a conversation ever existed. The bigint `id` is never exposed.

## Alternatives considered

- Store the conversation as one JSON document: one write, but no way to query turns or tool calls, and a lock would have to cover the whole document.
- Rebuild the history from turns (user text and answer text): smaller, but the tool uses and results of earlier turns would be lost and the replay would not be exact.
- `jsonb` for content: indexable, but not byte-faithful.
- A message count budget: simpler, but one tool result can be 8000 bytes, so the number of messages says little about the size of the request.
- Authentication tokens or sessions: nothing in the MVP has users (ADR 0037); a conversation has no owner to check against.
- Optimistic concurrency (a version column, retry on conflict): a turn calls the model and runs tools, so a conflict would be found after the cost was paid.
- One transaction with a row lock for the whole run (the first version of this ADR): simple and strictly serial, but it holds a connection "idle in transaction" for every chat in flight, for a minute and more, and a concurrent turn, confirmation or decline waits silently for it. Replaced by the busy marker.
- Queue the second request behind the first (advisory lock, wait): the client sees a slow request instead of an answer it can act on; a 409 with `Retry-After` is explicit.

## Consequences

Anyone who learns a conversation id can read the conversation, which includes the contact details the user typed, and can confirm or decline its pending actions. The id travels in URLs and request bodies, so it appears in access logs of anything in front of the application. The MVP accepts that; real users would need an owner (ADR 0037 already says authentication has to come before private data). A conversation holds at most `agent.chat.max_turns` (50) turns, so it is read in full on every turn before the window cuts it only up to that size; the next message answers 422 and the client starts a new conversation. Pruning or a per-message size column is a later change. A busy conversation refuses instead of queueing: a client that sends two messages in quick succession, or confirms while the assistant is still answering, gets 409 and has to retry; the marker is a lease, not a lock, so a run that outlives `busy_ceiling_seconds` (a provider call that ignores the run's wall-clock check) loses its conversation to the next request and its answer is dropped (the model was paid for and the user gets 409). The ceiling is a trade: longer wastes less work but blocks a conversation longer after a crash. The marker is checked with the clock of the application, not of the database, so the application servers must agree on the time. Time between the two transactions is not covered by any lock; what the run saw (history, tool calls) cannot change meanwhile only because every writer of the conversation honours the marker.