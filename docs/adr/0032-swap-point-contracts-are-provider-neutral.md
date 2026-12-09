# 0032. Swap-point contracts are provider-neutral

## Status

Accepted

## Date

2026-11-27

## Context

ADR 0022 says the application defines a contract where Laravel has no driver system, but not what the contracts look like. Later stages build the agent loop, retrieval and the outbox on them, so their shape has to be fixed before the first real provider exists and must not leak a provider's wire format.

## Decision

- `VectorStore` (`upsert`, `delete`, `nearest`) addresses a named collection, a string key and a `list<float>` vector; `nearest` returns `VectorMatch` (key, cosine similarity, higher is closer) and takes equality filters as column => scalar. The pgvector implementation stores the embedding as a column on the owning table; `config/vector.php` maps a collection to table, key column and embedding column.
- `Embedder` (`embed`, `dimensions`, `model`) turns texts into vectors in order; `model()` is a version string that callers store next to the vectors to detect stale ones.
- `LlmClient` has one method, `chat(LlmRequest): LlmResponse`. Requests and responses are small readonly classes: messages are a role plus content blocks (`TextBlock`, `ToolUseBlock`, `ToolResultBlock`), tools are name, description and a JSON Schema array, the stop reason is the enum `end_turn`, `tool_use`, `max_tokens`, usage is input and output tokens. The shapes follow the common denominator of provider tool calling.
- `EventBus` has one method, `publish(name, eventId, payload)`; the event id is what consumers deduplicate on.
- Stubs implement the same contracts and throw `DriverNotImplemented`, which names the driver.
- Each contract is an interface because it is a swap point; the value objects are not.

## Alternatives considered

- Pass provider arrays through: nothing to maintain, but every caller and every test depends on one provider's format.
- A richer content model (images, streaming, thinking blocks): nothing in the MVP uses it; it can be added to the readonly classes later without changing the interface.
- A repository class per table on top of `VectorStore`: a layer without a second user.

## Consequences

Callers and tests work against plain value objects. A provider adapter maps its wire format to these classes and back. Features missing from the shapes (streaming, image blocks) need a new class or field first, which is a visible change to the contract.
