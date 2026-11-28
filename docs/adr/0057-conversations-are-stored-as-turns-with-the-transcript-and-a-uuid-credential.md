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
- A turn is one transaction: lock the conversation row (`SELECT ... FOR UPDATE`), load the history, run the loop, store the turn, its messages and its tool calls. Two requests for one conversation run one after the other; a run that failed (provider error, a limit) is stored with its stop cause; an exception rolls the whole turn back. The lock is held while the model is asked, so one conversation has one running turn; other conversations are not blocked.
- The history sent to the model is bounded by characters (`agent.chat.history_max_chars`, 60000): the most recent messages whose stored JSON adds up to the budget, starting at a user message that holds text, so a tool use is never separated from its result. The grounding of a later turn is built from all stored tool calls of the conversation, not only from the messages inside the window.
- `public_id` is a random UUID (version 4, 122 random bits). It is the only credential of a conversation in the MVP: whoever holds it can read and continue the conversation and confirm its pending actions. An unknown id and a malformed id both answer 404 with the same body, so the API does not say whether a conversation ever existed. The bigint `id` is never exposed.

## Alternatives considered

- Store the conversation as one JSON document: one write, but no way to query turns or tool calls, and a lock would have to cover the whole document.
- Rebuild the history from turns (user text and answer text): smaller, but the tool uses and results of earlier turns would be lost and the replay would not be exact.
- `jsonb` for content: indexable, but not byte-faithful.
- A message count budget: simpler, but one tool result can be 8000 bytes, so the number of messages says little about the size of the request.
- Authentication tokens or sessions: nothing in the MVP has users (ADR 0037); a conversation has no owner to check against.
- Optimistic concurrency (a version column, retry on conflict): a turn calls the model and runs tools, so a conflict would be found after the cost was paid.

## Consequences

Anyone who learns a conversation id can read the conversation, which includes the contact details the user typed, and can confirm or decline its pending actions. The id travels in URLs and request bodies, so it appears in access logs of anything in front of the application. The MVP accepts that; real users would need an owner (ADR 0037 already says authentication has to come before private data). A long conversation grows without bound in the database and is read in full on every turn before the window cuts it; pruning or a per-message size column is a later change. Holding a row lock for the length of a run means a stuck provider call holds the conversation until the run's wall-clock limit (`agent.limits.timeout_seconds`).
