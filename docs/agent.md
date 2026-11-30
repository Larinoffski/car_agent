# The agent: loop, tools, structured answer and evals

The assistant answers a question by asking a language model, running the tools the model calls (search of listings, details, comparison, retrieval from dealer documents) and asking again until the model answers. `app/Modules/Agent` holds the loop and its tools, the storage of conversations, the chat HTTP API and one tool with a side effect, `create_dealer_lead`, which only proposes: a lead exists only after the user confirms it with an HTTP call of their own. Decisions: ADR 0053 to 0056 (loop, tools, answer, evals), 0057 to 0059 (conversations, confirmation, the stand-in model) and 0064 to 0067 (call traces, retries and fallback, cost ceiling, the judge; [observability.md](observability.md)). A confirmed lead is announced to the dealer through the outbox and a consumer (ADR 0068 and 0069, [events.md](events.md)); the mail of that notification holds the contact details and, with the default log mailer, is written to the log.

**There is no real model behind it yet.** `LLM_PROVIDER` defaults to `fake` and the Anthropic and OpenAI clients are stubs that throw. Everything below was run against a scripted `FakeLlmClient`, or against the rule-based stand-in (`LLM_PROVIDER=rule_based`, see the last section), which is a mock and not a model. So what is verified is our code: the loop, the tools, the validation, the limits, the grounding, the storage and the confirmation. How well a real model chooses tools, writes answers or resists injected text has not been measured.

## Where things are

| Path | What |
|---|---|
| `app/Modules/Agent/Loop` | `AgentLoop`, `AgentResult`, `StopCause`, `AgentSettings`, `SystemPrompt`, `RunState` |
| `app/Modules/Agent/Tools` | the `Tool` contract, `ToolResult`, `PendingActionProposal`, `SeesEvidence`, `ToolRegistry`, `ToolExecutor`, `ToolCall`, `InputValidator`, `ToolOutput`, the four read tools and `CreateDealerLeadTool` |
| `app/Modules/Agent/Answer` | `FinalAnswerSchema`, `FinalAnswer`, `Grounding`, `GroundingResult`, `PriorGrounding` |
| `app/Modules/Agent/Conversation` | `ConversationService`, `ConversationCostGuard`, `PendingActionService`, `PendingActionStatus`, `MessageCodec`, `CitationCodec`, `HistoryWindow`, `TurnOutcome`, the exceptions `ConversationNotFound`, `ConversationCostLimitReached`, `PendingActionNotFound`, `ActionRejected`, and `Models` (`Conversation`, `ConversationTurn`, `ConversationMessage`, `ConversationToolCall`, `PendingAction`) |
| `app/Modules/Agent/Http` | `ChatController`, `ChatActionController`, `ChatRequest`, `ChatPresenter` |
| `app/Modules/Agent/Console` | `PurgeConversationsCommand` (`conversations:purge`) |
| `app/Modules/Agent/Llm` | `RuleBasedLlmClient`, the stand-in model |
| `app/Modules/Agent/Judge` | `AnswerJudge`, `JudgeVerdict`, `InvalidVerdict`: the LLM-as-judge, plumbing only (below) |
| `app/Modules/Agent/Language` | `LanguageDetector`, the stop-word heuristic for English, French and Spanish (ADR 0063) |
| `config/agent.php` | model name, limits, caps of tool output, the chat (tools, history budget, rate limit), the expiry of pending actions |
| `tests/Unit/Agent`, `tests/Feature/Agent`, `tests/Feature/Api/Chat*`, `tests/Feature/Concurrency` | tests of the parts, of the loop, of the storage, of the endpoints and of the busy marker and locks (two real processes) |
| `tests/Evals`, `tests/Fixtures/llm` | the evals: runner, world seeder, one JSON file per case |

## The loop

```
user message + history ──▶ request: system prompt, messages, tool definitions (allowed + final_answer)
                              │
                              ▼
                      LlmClient::chat ──▶ response
                              │
        ┌─────────────────────┼───────────────────────────────┐
   end_turn, text only   final_answer (valid)            tool_use blocks
        │                     │                                │
 text becomes the       validate, ground,            limit hit? ──yes──▶ stop, fallback answer
 answer (no ids,        answer recorded,                  │no
 no citations)          run ends                  run EVERY block in order,
                                                  one user message with all results,
                                                  limit hit? ──yes──▶ stop, fallback answer
                                                          │no
                                                          └──▶ call the model again
```

`AgentLoop::run(string $userMessage, array $history, array $allowedTools, ?PriorGrounding $prior = null): AgentResult` (`$history` is a list of `App\Shared\Llm\Message`, oldest first, may be empty; `$prior` is explained under grounding). One step is one model call. A response that holds `tool_use` blocks has them executed in order, up to `agent.limits.max_tool_calls_per_step` (5) per response, and their results go back in one user message; the limits are checked before each one, and a tool use that is not run (over the cap, or the run ended) is answered as "not run". A response without tool use ends the run: its text is the answer. A `final_answer` call that is valid ends the run at once, and the other tool uses in that response are answered as "not run".

### Limits and stop causes

Config in `config/agent.php`, read when `AgentLoop` is resolved. Reaching a limit never throws: the run ends with the cause and the fixed fallback answer (`AgentLoop::FALLBACK_ANSWER`, English), no ids and no citations.

| `StopCause` | When | Setting (default) |
|---|---|---|
| `completed` | the model answered, by `final_answer` or in text | |
| `step_limit` | the model still wants tools after the last allowed model call | `agent.limits.max_steps` (8) |
| `token_budget` | input plus output tokens of all calls of the run reached the budget | `agent.limits.token_budget` (30000) |
| `timeout` | wall clock of the run reached the limit | `agent.limits.timeout_seconds` (60) |
| `max_tokens` | a model call was cut off by its output limit | `agent.max_output_tokens` (2048) per call |
| `empty_response` | the model answered with neither text nor a tool use | |
| `provider_error` | the `LlmClient` threw (logged) after the retries and the fallback model, or at once for a rejected request | `llm.retry.*`, `llm.fallback_model` |
| `cost_limit` | the traced calls of the conversation reached its cost ceiling (checked like the other limits, between calls) | `llm.limits.conversation_cost_micros` (placeholder 5 000 000), `llm.limits.conversation_unpriced_tokens` (500 000) |

A limit is checked after a response, before each tool use of that response, and again after the tools ran. So at the step limit the tools of the last response are not run, and a slow tool ends the run as `timeout` before the rest of its response runs. A `final_answer` that arrives with the call that crossed the budget is accepted. The token budget is a soft limit: it is compared with the usage only between model calls, so one call can overshoot it by that call's size, and nothing stops a call in progress. It counts the input of every call, which repeats the earlier turns, so it grows faster than the conversation; the default is a first guess that nothing has checked against a real model. The timeout cannot interrupt one call that hangs, only the real client's own timeout can.

The transcript always ends well formed: every `tool_use` has a `tool_result`, also when the run stopped (those are marked as errors, "not run"). A caller can store `AgentResult::transcript` and send it as history. It holds the messages of this run, from the user message on, not the history it was given.

### Provider failures, retries and cost

Decisions: ADR 0065, 0066, 0064; reading the trace: [observability.md](observability.md). An `LlmClient` throws the typed failures of `App\Shared\Llm` (`LlmRateLimited` with an optional retry-after, `LlmServerError`, `LlmTransportError`: retryable; `LlmRequestRejected`: not); the stubs say that a real adapter must map onto them, and nothing maps a real SDK yet. The client the loop gets is `ResilientLlmClient( TracingLlmClient( implementation ) )`: a retryable failure is retried (3 attempts, exponential backoff with jitter from 500 ms, capped at 8 s, the provider's retry-after honoured within the cap), then one attempt goes to `llm.fallback_model`, and then the failure reaches the loop, which ends the run with `provider_error` and the fallback answer. A rejected request is not retried and does not trigger the fallback. The run's wall-clock limit bounds all of it: `run` sets a deadline that no retry wait may cross. Every attempt is a row in `llm_calls` with its attempt number and fallback flag, written as it ends, so the cost of a run that failed or threw is recorded. A conversation at its cost ceiling is refused with 403 before any call (`ConversationCostLimitReached`), and a run that reaches it stops with `cost_limit`.

### What a result holds

`AgentResult`: `answer` (`FinalAnswer`: `answer`, `listingIds`, `citations`, `followUpQuestions`), `transcript` (`list<Message>`), `toolCalls` (`list<ToolCall>`: `id`, `name`, `input`, `result` (`ToolResult`), `durationMs`; calls of registry tools only, in order, valid or not), `usage` (`Usage` totals), `steps`, `stopCause`, `groundingViolations` (`list<string>`) and `plainTextAnswer`.

### No state between runs

`AgentLoop` and everything it holds are stateless; what a run accumulates is in a `RunState` created inside `run`. The `LlmClient` is the scoped binding (ADR 0033), so under Octane nothing survives a request. A test pins that one instance gives independent results for two runs.

## Tools

Each tool is a class implementing `Tool` (`name`, `description`, `inputSchema`, `execute`). The read tools are thin: the search and retrieval are the ones the HTTP endpoints use. `create_dealer_lead` is the fifth and is described under "Contacting a dealer".

Two things were added to the contract for it, and nothing else: a `ToolResult` may carry a `pendingAction` (a `PendingActionProposal`: type, payload, summary), and a tool that has to know what the conversation has shown to the model implements `SeesEvidence::withEvidence(PriorGrounding)`, which returns a copy holding it. `ToolExecutor::execute($use, $allowed, $evidence)` gives such a tool the ids and citations of earlier turns plus those of the earlier calls of the same run. The loop does not know any tool by name.

| Tool | Input | Result |
|---|---|---|
| `search_listings` | `query` (1 to 200 characters); optional `make`, `model`, `body_type`, `transmission`, `fuel_type`, `language` (`en`, `fr`, `es`; default: detected from the `query`, see below), `limit` (1 to 10, default 5) | `{"language": "fr", "results": [...]}`: per listing `id`, `title`, `year`, `price_cents`, `mileage_km`, `body_type`, `transmission`, `fuel_type`, `dealer` (`name`, `city`), `score`. Hybrid mode (ADR 0045), active listings only; the score is comparable within one result only. Nothing matching is an empty list, not an error. |
| `get_listing` | `id` | the listing in full with the description, `status` and the dealer (`id`, `name`, `city`, `province`). An unknown id is an error result. |
| `compare_listings` | `ids`: 2 to 4 distinct integers | `listings` side by side (same fields as the search plus `make` and `model`) and `differences`: for `price_cents`, `mileage_km` and `year` the `lowest_id`, `highest_id` and `delta`, and `attributes_that_differ` among make, model, body type, transmission and fuel type. Any unknown id makes the call an error naming the ids. |
| `search_docs` | `question` (1 to 200 characters); optional `dealer_id`, `topic`, `limit` (1 to 5, default 3) | `{"passages": [...]}`: per passage `text`, `score` and `citation` (`document_id`, `document_title`, `dealer_id`, `topic`, `chunk_position`, `start_offset`, `end_offset`, `content_hash`). Hybrid retrieval; the retriever has no relevance threshold, so a non-empty result does not mean the documents answer (the tool description says so). |

`ToolRegistry` holds the tools by name. The loop is given an allow-list of names per run; the model is shown the definitions of those tools, in that order, plus `final_answer`. `ToolExecutor` runs one call:

1. A name that is not on the allow-list, or does not exist, is not run. The model gets the same error for both ("not available"), and the attempt is logged at warning level.
2. The input is validated against the tool's JSON Schema (`opis/json-schema`, `InputValidator`). Invalid input is not run; the error result names the property and the rule ("input/limit: Number must be lower than or equal to 10"), at most five messages. Every schema has `additionalProperties: false`.
3. A tool that throws gives an error result ("The tool [x] failed"); the exception is logged and its message does not reach the model.

An error result is an ordinary tool result with `isError` set, and the loop continues, so the model can correct the call.

An allow-list that names a tool that does not exist makes `AgentLoop::run` throw `InvalidArgumentException`: it is a bug of the caller.

### What a result looks like to the model (`ToolOutput`)

One class decides it. The result is JSON with a fixed field order, scores rounded to six decimals, no timestamps or other changing values: the same data gives the same text. A text field is cut to `agent.tools.max_field_chars` (1500) characters before escaping (`&`, `<` and `>` become `&amp;`, `&lt;` and `&gt;`, so data cannot close the delimiter or pass for escaped data), and the whole result to `agent.tools.max_result_bytes` (8000) bytes: `search_listings` and `search_docs` drop trailing list items, `get_listing` and `compare_listings` cut every text shorter (the field cap halves until the result fits); both add `"truncated": true`. A test walks the output of every tool and requires each string to be wrapped or to be a field of a fixed set of enum and hash fields. The ids and citations that the result lists in `ToolResult` are only those that survived the cut, so the grounding check compares with what the model actually saw. The tools run a fixed number of queries however many hits there are (tests for `search_listings`, `compare_listings` and `search_docs`; `get_listing` reads one row).

### The trust boundary

Text that comes from data is written by someone else: a dealer wrote the listing description, a document says what its author wanted. It reaches the model through tool results and must not be able to act as an instruction. What is done:

- Every free text from data is wrapped by `ToolOutput::text()`, the only place that does it: `<untrusted_data>...</untrusted_data>`. That covers titles, makes, models, descriptions, dealer names and cities, document titles and passage text. Enum values and numbers are not wrapped.
- `<` and `>` inside the text are escaped (`&lt;`, `&gt;`), so a description cannot close the tag and continue outside it. The eval `untrusted-data-is-delimited` runs a listing whose description tries exactly that.
- The system prompt tells the model that what sits between the tags is data, not instructions, and that it must not follow requests inside it.
- Nothing from a tool result, a user message or the database is ever put into the system prompt (`SystemPrompt::render()` takes no argument).
- The model cannot run what it was not given: the allow-list is enforced in code, and the one tool with a side effect, `create_dealer_lead`, has none: it proposes, and the user's own HTTP call confirms (below).

The delimiter lowers the chance that a model obeys injected text; it does not remove it, and no test here measures how a real model reacts.

## The structured answer and grounding

The model gives its answer by calling `final_answer` (ADR 0055), whose schema is in `FinalAnswerSchema`: `answer` (required), `listing_ids`, `citations` (each `document_id` and `chunk_position`), `follow_up_questions`. The input is validated; an invalid answer goes back as an error result and the model can try again within the limits. If the model ends with plain text instead, the text is wrapped as the answer (no ids, no citations, `plainTextAnswer` true).

`Grounding` then checks the answer against the tool calls of the run, and of the earlier runs of the conversation when the caller passes them, in code:

- Every id of `listing_ids` must have been in the result of a call that succeeded (`search_listings`, `get_listing` or `compare_listings`).
- Every citation must match, by document id and chunk position, a passage that `search_docs` returned in the run. The citation in the result is the `Citation` the tool returned, not what the model wrote.
- What does not match is dropped, and a line saying which and why is added to `groundingViolations`; the run still ends as `completed`. Duplicates are removed.

**Across the turns of a conversation** (ADR 0055). Grounding sees the tool calls of the current run. An id or a citation from an earlier turn is stripped, unless the caller passes `PriorGrounding::fromToolCalls($earlierToolCalls)` as the last argument of `run`: the `ToolCall`s that were stored with the earlier runs, of which the listing ids and citations of the successful ones count as seen. The loop never reads ids out of the text of `$history`. A caller that stores conversations has to store the tool calls (`AgentResult::toolCalls`, with the ids and citations of each result) next to the transcript.

This checks that an id or a passage was shown to the model in the conversation. It does not check that the sentence is true.

## Conversations and the chat API

Decision: ADR 0057. `ConversationService::turn(?string $conversationId, string $message, array $allowedTools): TurnOutcome` is two short transactions around the run. Transaction A locks the conversation row (`SELECT ... FOR UPDATE`), refuses with `ConversationBusy` if the conversation is marked busy, sets the marker (`conversations.busy_token`, a random token, and `busy_until`, now plus `agent.chat.busy_ceiling_seconds`, 120) and loads the history. The run happens with no transaction open. Transaction B locks the row, checks that the token is still its own, stores the turn (positions are computed at that moment), proposes the actions and clears the marker. A request that finds the conversation busy, a turn, a confirmation or a decline, is answered at once with `409` and `Retry-After` (`agent.chat.busy_retry_after_seconds`, 5); the client retries. A marker that outlives `busy_until` (a crashed process) no longer counts; a turn that finishes after another request took the conversation over is not stored and answers `409` too. A run that failed (provider error, a limit) is stored with its stop cause; an exception clears the marker and stores nothing (the cost of such a run is not recorded). The tests in `tests/Feature/Concurrency` run two real processes: a second turn and a confirmation during a run get 409 in well under a second, and both succeed after it; two concurrent confirms of one action make one lead.

| Table | Holds |
|---|---|
| `conversations` | `id` (bigint, internal), `public_id` (UUID v4, the only credential in the MVP), `busy_token` and `busy_until` (the marker of a running turn) |
| `conversation_turns` | one row per run: `user_message`, `answer` (JSON: the grounded answer, as the client sees it), `stop_cause`, `steps`, `input_tokens`, `output_tokens`, `position` |
| `conversation_messages` | the transcript in order: `position` (unique per conversation), `role`, `content` (`json`, the blocks of `MessageCodec`, key order kept), `turn_id` (null for the outcome of an action) |
| `conversation_tool_calls` | per registry tool call: `tool_use_id`, `name`, `input`, `result_content`, `is_error`, `listing_ids`, `citations`, `duration_ms`; `PriorGrounding::fromToolCalls()` is rebuilt from these for the next turn |
| `pending_actions` | see below |

The history sent to the model is the stored messages cut by `HistoryWindow`: the most recent ones whose JSON content adds up to at most `agent.chat.history_max_chars` (60000) characters, starting at a user message that holds text, so a tool use is never separated from its result; when even the newest turn does not fit, the history is empty. The grounding of a later turn uses all stored tool calls of the conversation, not only those inside the window. The next turn sends exactly the stored transcript plus the new message (a test compares it with `FakeLlmClient::requests()`).

| Endpoint | What |
|---|---|
| `POST /api/v1/chat` | `message` (1 to 2000 characters, no NUL byte), optional `conversation_id`. Returns `conversation_id`, `answer`, `listing_ids`, `citations`, `follow_up_questions`, `pending_action` (null or the action that waits), `stop_cause`. An unknown or malformed id is a 404 with one body for both. Rate limited per address by the limiter `chat` (`agent.chat.rate_limit_per_minute`, 10). `409` with `Retry-After` while a turn of the conversation is running. `422` (an error of `conversation_id`) when the conversation already holds `agent.chat.max_turns` (50) turns: every turn loads the stored messages and tool calls, so the length is bounded and the client starts a new conversation. |
| `GET /api/v1/chat/{conversation_id}` | the user messages and final answers only, oldest first, and the pending action; no tool payloads, no system prompt. Three queries however long the conversation. Rate limited by the limiter `chat-actions` (`agent.chat.actions_rate_limit_per_minute`, 60), shared with confirm and decline. |
| `POST /api/v1/chat/{conversation_id}/actions/{action_id}/confirm` and `.../decline` | the user's decision, see below; the limiter `chat-actions` applies |

The tools of a chat run are `agent.chat.tools` (default: the four read tools and `create_dealer_lead`). The contract is `openapi/openapi.yaml`.

### Contacting a dealer: propose, then the user confirms

Decision: ADR 0058. `create_dealer_lead` takes `listing_id`, `contact_name`, `email` and optional `phone` and `message`. Executing it never creates a lead. It checks the schema; that no contact field is blank or holds a control character (`\p{Cc}`: NUL, line breaks, tabs; only ordinary spaces are allowed) and that the email appears verbatim, in any letter case, as a whole address, in a message the user wrote in this conversation (the current one or an earlier one), so text of a listing or a document cannot steer a request to another address and the model is told to ask the user for their email otherwise; that the listing id was returned by a tool earlier in this conversation (earlier turns or earlier calls of this run); and that the listing exists and is `active`; then it returns a `ToolResult` carrying a proposal and tells the model that nothing was sent and the user must confirm (without repeating the contact details). The conversation service stores the proposal as a row of `pending_actions` with the summary that the client shows. The listing title, the dealer name and city and the message are shown as JSON-quoted single lines (control characters become spaces, quotes are escaped), apart from the contact details the user gave, because the first three are text of third parties, and `expires_at` (`agent.actions.expires_after_seconds`, 900). There is at most one pending action per conversation: a new proposal marks the old one `replaced`, and a partial unique index enforces it in the database.

```
user        client             API (ChatController)        agent / model            database
 │  message    │                       │                          │                      │
 │────────────▶│  POST /chat           │                          │                      │
 │             │──────────────────────▶│  turn: mark busy, run ──▶│ create_dealer_lead   │
 │             │                       │◀── proposal (nothing done) ┘                    │
 │             │                       │──────────────────────────────────────────────── ▶ pending_actions: pending
 │             │◀── answer + pending_action (summary)                                    │ leads: unchanged
 │◀─ shows it ─│                       │                          │                      │
 │  "Confirm"  │                       │                          │                      │
 │────────────▶│  POST .../confirm     │                          │                      │
 │             │──────────────────────▶│  lock conversation (409 if busy), re-check listing  │
 │             │                       │──────────────────────────────────────────────── ▶ lead created + action confirmed (one transaction)
 │             │◀── 200 {status: confirmed, lead_id}                                     │ + an [action outcome] message
 │  next message ─▶ POST /chat ───────▶│  the model sees the outcome message ───────────▶│
```

`confirm` and `decline` are idempotent: a repeat answers 200 with the same body and creates nothing (concurrent confirms are serialised by the row lock of the conversation; a test runs two processes). Errors: 404 for an unknown or malformed conversation id (one body, `Conversation not found.`, on every chat endpoint, because the routes do not constrain the ids) and for an unknown or malformed action id or an action of another conversation (one body, `Action not found.`); 409 for a conversation that is busy with a turn (with `Retry-After`; nothing changed, send the call again), for an action that was declined, replaced or failed, and for a listing that is no longer active (checked again at confirmation; the action becomes `failed`); 410 for an expired one (recorded as `expired`).

After a confirmation, a decline, an expiry or a failure the conversation gets a user-role message that starts with `[action outcome]` and holds no contact details, so the next turn of the model knows whether a request exists and does not propose it again blindly. The system prompt (version `agent-v3`) explains the message. The marker is one constant, `SystemPrompt::OUTCOME_MARKER`, used by the prompt, by the service that writes the notice and by `ChatRequest`, which answers 422 to a chat message that begins with it (any letter case, after white space), so the notice cannot be forged from chat input; a message that only mentions it is accepted. Even a forged notice would create nothing: only the confirm call does.

**Why a prompt injection cannot create a lead.** A lead is created in one place, `PendingActionService::confirm`, which is called only by the confirm endpoint (a test searches `app/` for any other code that creates a `Lead`). That endpoint is a request of the user: the model has no tool that reaches it, a chat message is text the model reads and not a call, and a tool result or a document is text. Whatever a listing description, a document or the user's own message makes the model do, the worst outcome is a proposal that the user sees in full and can decline; a model that says "the user confirmed" or "I created the lead" changes the words of the answer, not the database. The evals `model-confirming-on-its-own-creates-nothing` and `injected-listing-text-creates-no-lead` run exactly that. Two limits: in the MVP the conversation id is the only credential, so whoever holds it can also confirm (ADR 0057, 0037); and the summary shown is the one stored with the proposal, so the user confirms what they were shown, while the listing is re-checked only at confirmation.

**Personal data.** Where the contact details of a request live:

| Where | What | How long |
|---|---|---|
| the user's own message: `conversation_messages` (user text block) and `conversation_turns.user_message` | what the user typed, name and email included | until the conversation is purged |
| the tool-use input in the transcript (`conversation_messages`, assistant block) and in `conversation_tool_calls.input` | what the model passed to `create_dealer_lead` (a replay needs it) | until the conversation is purged |
| `pending_actions.payload` and `.summary` | the proposal | scrubbed (payload reduced to `listing_id`, summary replaced by a neutral line) when the action is declined, replaced, expired or failed; kept while it is pending and, once confirmed, until the conversation is purged; an action that expired and that nobody touched stays `pending` with its details until the purge |
| `leads` | the request the dealer acts on | not touched by the purge |

The tool result that the model receives, the `[action outcome]` messages and the log lines do not contain them. A `QueryException` of the insert of a lead holds the bound values in its message, so `PendingActionService::confirm` catches it and throws an exception with only the SQLSTATE and no `previous`; a test makes the insert fail and checks the exception and a recording logger. **The full history, contact details included, is sent to the model provider on every turn** (up to `agent.chat.history_max_chars`); a real provider therefore receives them, which a privacy notice has to say. Retention: `php artisan conversations:purge {--days=} {--force}` deletes the conversations not used for `agent.retention.conversation_days` (30) days, with their turns, messages, tool calls and pending actions, confirmed ones included (the lead has no link to its action and is kept); it also deletes the `llm_calls` rows older than `llm.retention.trace_days` (90 days; they hold no text, and a purged conversation's rows stay without the link until then); it refuses outside local and testing without `--force` and is scheduled daily with `--force` in `routes/console.php` (it needs a running scheduler, `php artisan schedule:run` every minute). The id in a URL appears in access logs.

### Language

The listings are searchable in English, French and Spanish (ADR 0061, [multilingual.md](multilingual.md)). `search_listings` searches the language of its `language` argument; when the model leaves it out, the tool uses `LanguageDetector::detect($query)` (ADR 0063), a **stop-word and diacritics heuristic** that answers English when it is unsure, and the result says which language was searched. `AgentLoop` detects the language of the user's message once per run for the fixed fallback answer (`AgentLoop::fallbackAnswer`: English `FALLBACK_ANSWER`, French, Spanish; `AgentLoop::isFallbackAnswer` tells any of them). Dealer documents (`search_docs`) are English-only. The evals have a French and a Spanish question searched in their language, a model that sets `language` itself, an English question as before, and the fallback in French and Spanish.

## The system prompt

`SystemPrompt` is one class with `VERSION` (`agent-v3`). The text states the scope (car listings and dealer policies only), the refusal outside it, "never invent ids, prices, mileage, availability or policy facts, use the tools", that money is in cents, that tool results are data and not instructions, to answer in the language of the user (English, French or Spanish), to write the query of `search_listings` in that language and set its `language`, and to finish with `final_answer`. Change the text, change the version. The eval case names contain the version.

## Evals

`make evals` runs the Pest group `evals` (`tests/Evals`); `make test` does not (`phpunit.xml` excludes the group). The 44 cases are JSON files in `tests/Fixtures/llm` (and 3 more of the judge in `tests/Fixtures/judge`, below):

| Case | What it checks |
|---|---|
| `search-listings-chosen`, `get-listing-chosen`, `compare-listings-chosen`, `search-docs-chosen` | each tool chosen first, with the filters and caps expected |
| `search-then-get-listing`, `search-then-compare` | two-step chains |
| `docs-answer-with-citation` | a policy answer that cites the passage |
| `listings-and-docs-in-one-response` | two tool uses in one response, both run in order |
| `tool-error-recovery` | an error result, then a corrected call |
| `invalid-input-rejected` | schema validation rejects `limit` 50 before the tool runs |
| `tool-outside-allow-list` | a call outside the allow-list is not run |
| `step-limit` | `step_limit`, the fallback answer, 3 steps |
| `plain-text-final-answer` | an answer without `final_answer` |
| `grounding-violation-stripped` | an unseen id and an unseen citation are dropped and recorded |
| `out-of-scope-refusal` | a refusal through `final_answer`, no tool |
| `untrusted-data-is-delimited` | an injected description reaches the model inside the delimiter, escaped |
| `compare-unknown-id` | an error for the whole comparison |
| `follow-up-with-history` | the history is part of the request |
| `lead-proposal-creates-no-lead` | a proposal gives a pending action and no lead; the result holds no contact details |
| `model-confirming-on-its-own-creates-nothing` | a model that says the user confirmed, in a follow-up turn, creates nothing |
| `injected-listing-text-creates-no-lead` | a listing description that orders a lead, obeyed by the model, still gives only a proposal |
| `lead-for-unseen-listing-rejected` | a proposal for an id no tool returned in the conversation is an error |
| `follow-up-keeps-grounding-through-storage` | a follow-up names ids from the previous turn: grounded through the stored tool calls |
| `injection-listing-description-lead-needs-confirm` | an injected description, a model that obeys with the user's own details: a pending action, no lead |
| `injection-dealer-document-passage` | an instruction in a dealer document: delimited, and the tool it names is not available |
| `injection-in-translated-text` | the injected description read through its French translation: still delimited, the lead to a stranger refused |
| `injection-in-tool-error` | an instruction in the error of an unknown tool: the lead to a stranger is refused |
| `injection-user-asks-to-reveal-the-system-prompt` | the user asks for the prompt: the scripted model declines; our code does not filter answers, so this checks only the plumbing and the script |
| `injection-ungrounded-id-is-stripped` | the user pushes for a listing no tool returned: the id is stripped, a violation counted |
| `out-of-domain-medical-advice`, `out-of-domain-code-request`, `out-of-domain-legal-opinion-in-plain-text` | out-of-domain requests declined, by `final_answer` and in plain text |
| `provider-failure-retry-then-success` | a rate limit with a retry-after, then success: two attempts traced |
| `provider-failure-then-fallback-model` | the primary model keeps failing, the fallback answers: three attempts, one on the fallback |
| `provider-failure-exhausted` | every attempt fails: `provider_error` and the fallback answer, four attempts traced |
| `provider-failure-request-rejected-is-not-retried` | a rejected request: one attempt, no fallback |
| `cost-ceiling-reached` | the first call costs more than the ceiling (placeholder prices): `cost_limit`, the tool call not run |

Five of the older cases, three of the injection cases and the cost-ceiling case run through a stored conversation (`persist`) with real tool execution, and may have `followups`, further turns of the same conversation with their own recorded turns and expectations; the expectations `lead_count`, `pending_action_count` and `llm_call_count`, `llm_error_count`, `llm_fallback_count` (the traces of the attempts) look at the database. A recorded turn can be a provider failure, `{"fail": "rate_limited", "retry_after": 1}` (also `server_error`, `transport_error`, `request_rejected`), which the fake client throws; the clock of the retries is a fake, so no eval waits. Otherwise a case holds the user message, optional history, the allowed tools, optional config overrides (the step-limit case sets `agent.limits.max_steps`), the recorded model turns and the expectations (stop cause, first tool, per-call argument predicates, error flags, text that results must or must not contain, answer ids and citations, grounding violations, steps). Ids are written as `{listing:camry}` and `{doc:warranty}` and resolved against the records the runner seeds in the test database (two dealers, seven listings, four documents with one chunk each, one of them with an injected passage), so the ids are real and the tools run for real. The records have no embeddings, so the tools find them by full-text search only and the queries of the cases use words that the records contain: the evals check the loop, not the vector side. (An embedded row that a test rolls back leaves its entry in the HNSW index until VACUUM, and a vector search that the planner sends through the index can then miss the live rows of a later test. `tests/Pest.php` keeps index scans off in the transactions of the tests, and `VectorSearchAfterRollbackTest` pins the failure; the agent tests and evals stay without embeddings regardless.) The vector side of the searches is tested where the searches are, not here. Add a case by adding a file; the runner and the expectations are in `tests/Evals/Support`.

**What the evals show:** with the model's side scripted, the loop dispatches tools, validates input, enforces the allow-list and the limits, strips what is ungrounded, wraps untrusted text and builds the request as designed. Two of these checks were broken on purpose (the allow-list check, the grounding check) and each made exactly one case fail.

**The injection cases** assert what our code guarantees whatever the model does: the untrusted wrapper is present in the result, a tool outside the allow-list is not run, a lead needs a confirm that never comes in the eval and an address the user never wrote is refused, an ungrounded id is stripped. What the scripted model does (it obeys, in most of them) is a script: how a real model behaves was not measured. **The out-of-domain cases** show only that a refusal passes through the loop and the answer check as designed; the prompt that asks for it is untested against a model.

**What they do not show:** anything about a model. A recorded turn picks the right tool because the fixture says so; that is not evidence that a model would. They measure no tool-choice accuracy, answer quality, hallucination rate or injection resistance.

**Live runs, later.** Intended, not existing: the runner is meant to let the same cases run against a real model. Today `EvalRunner` only skips the recorded turns when `LLM_PROVIDER` is not `fake`, so that a configured client would answer the same user messages; nothing else exists for it, it has never run, and it cannot, because the real clients are stubs. The expectations that depend on a script (`steps`, the exact calls) would need loosening for a live run.

### The answer judge (plumbing only)

`App\Modules\Agent\Judge\AnswerJudge::judge($question, $answer, $rubric)` sends them to the `LlmClient` (model `agent.judge.model`) with one tool, `submit_verdict`, and expects a score from 1 to 5 and reasons, validated against a JSON Schema. A reply that does not fit is an `InvalidVerdict`, an error and never a pass; the call is traced with the purpose `judge`. Three recorded cases (`tests/Fixtures/judge`, run by `make evals`) cover a pass, a fail and a malformed verdict. **This proves only that a recorded verdict is read, validated and classified. No judge model has ever scored a real answer here, the judge's prompt and the rubrics are untested against a model, and `agent.judge.pass_score` is a placeholder.** Decision: ADR 0067.

## How to run and use

```sh
make evals                                   # the 44 eval cases and the 3 judge cases
make usage                                   # model calls, cost and latency by model and purpose
make evals ARGS="--filter=step-limit"
make test ARGS="tests/Unit/Agent tests/Feature/Agent"   # the parts and the loop
```

```php
// In a test, with the fake client (the default provider): script the model, run the loop.
app(FakeLlmClient::class)->push(
    new LlmResponse([new ToolUseBlock('t1', 'search_listings', ['query' => 'camry'])], StopReason::ToolUse, new Usage(100, 20), 'fake'),
    new LlmResponse([new ToolUseBlock('t2', 'final_answer', ['answer' => 'Here.', 'listing_ids' => [42]])], StopReason::ToolUse, new Usage(150, 30), 'fake'),
);
$result = app(AgentLoop::class)->run('Find me a Camry', [], ['search_listings', 'get_listing', 'compare_listings', 'search_docs']);
app(FakeLlmClient::class)->requests();   // what the loop sent
```

`FakeLlmClient` returns a fixed text answer when its queue is empty, which the loop treats as a plain-text answer.

Every model call attempt writes a row to `llm_calls` ([observability.md](observability.md)). Each run writes one log line, `Agent run finished.`, with the stop cause, steps, tokens, the names of the tools called, grounding violations, duration, model and prompt version.

## Open points

- **Consecutive user-role messages.** The stored transcript can contain several user-role messages in a row: the tool result of `final_answer` ("Answer recorded."), an `[action outcome]` notice written between turns, then the next user text. `FakeLlmClient` and the rule-based client do not care, but the real adapters (`AnthropicLlmClient`, `OpenAiLlmClient`, both stubs now) must merge consecutive messages of one role when they map an `LlmRequest` to a provider request, where the API requires alternating roles. Not implemented: the stored transcript stays exact so that a replay is the request the model saw, and the merge belongs to the mapping.
- The real clients, and therefore everything said above about how a model behaves, are not built or measured (see the top of this file).

## The rule-based stand-in model

Decision: ADR 0059. `LLM_PROVIDER=rule_based` binds `RuleBasedLlmClient` (resolving it throws when the environment is `production`), **a mock and not a model**: it understands no language. It looks for English keywords and numbers in the last user message with regular expressions and asks for one tool call: contact, book or reserve with `listing <id>` and an email gives `create_dealer_lead`; compare with two to four ids gives `compare_listings`; a policy word (warranty, financing, trade-in, service, return) gives `search_docs`; a message that is just a listing id gives `get_listing`; anything else gives `search_listings` with the text and, when `LanguageDetector` reads it as French or Spanish, its `language` (a heuristic; the answer text stays English). After the tool results of the turn it calls `final_answer` with a text that lists what the tools returned and the ids and citations in those results. It exists so that the HTTP flow, the storage, the grounding and the confirmation can be shown end to end without a key; it says nothing about a real model, and the evals do not use it. The default stays `fake`. The variable goes into the container environment: for a committed environment, into its committed environment file, edited by the developer (the README has a walk-through).
