# The agent: loop, tools, structured answer and evals

The assistant answers a question by asking a language model, running the tools the model calls (search of listings, details, comparison, retrieval from dealer documents) and asking again until the model answers. This stage is the loop and its read-only tools in `app/Modules/Agent`. There is no HTTP endpoint, no conversation storage and no tool with a side effect yet. Decisions: ADR 0053 to 0056.

**There is no real model behind it yet.** `LLM_PROVIDER` defaults to `fake` and the Anthropic and OpenAI clients are stubs that throw. Everything below was run against a scripted `FakeLlmClient`, so what is verified is our code: the loop, the tools, the validation, the limits, the grounding. How well a real model chooses tools, writes answers or resists injected text has not been measured.

## Where things are

| Path | What |
|---|---|
| `app/Modules/Agent/Loop` | `AgentLoop`, `AgentResult`, `StopCause`, `AgentSettings`, `SystemPrompt`, `RunState` |
| `app/Modules/Agent/Tools` | the `Tool` contract, `ToolResult`, `ToolRegistry`, `ToolExecutor`, `ToolCall`, `InputValidator`, `ToolOutput`, and the four tools |
| `app/Modules/Agent/Answer` | `FinalAnswerSchema`, `FinalAnswer`, `Grounding`, `GroundingResult`, `PriorGrounding` |
| `config/agent.php` | model name, limits, caps of tool output |
| `tests/Unit/Agent`, `tests/Feature/Agent` | tests of the parts and of the loop |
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
| `provider_error` | the `LlmClient` threw (logged) | |

A limit is checked after a response, before each tool use of that response, and again after the tools ran. So at the step limit the tools of the last response are not run, and a slow tool ends the run as `timeout` before the rest of its response runs. A `final_answer` that arrives with the call that crossed the budget is accepted. The token budget is a soft limit: it is compared with the usage only between model calls, so one call can overshoot it by that call's size, and nothing stops a call in progress. It counts the input of every call, which repeats the earlier turns, so it grows faster than the conversation; the default is a first guess that nothing has checked against a real model. The timeout cannot interrupt one call that hangs, only the real client's own timeout can.

The transcript always ends well formed: every `tool_use` has a `tool_result`, also when the run stopped (those are marked as errors, "not run"). A caller can store `AgentResult::transcript` and send it as history. It holds the messages of this run, from the user message on, not the history it was given.

### What a result holds

`AgentResult`: `answer` (`FinalAnswer`: `answer`, `listingIds`, `citations`, `followUpQuestions`), `transcript` (`list<Message>`), `toolCalls` (`list<ToolCall>`: `id`, `name`, `input`, `result` (`ToolResult`), `durationMs`; calls of registry tools only, in order, valid or not), `usage` (`Usage` totals), `steps`, `stopCause`, `groundingViolations` (`list<string>`) and `plainTextAnswer`.

### No state between runs

`AgentLoop` and everything it holds are stateless; what a run accumulates is in a `RunState` created inside `run`. The `LlmClient` is the scoped binding (ADR 0033), so under Octane nothing survives a request. A test pins that one instance gives independent results for two runs.

## Tools

Each tool is a class implementing `Tool` (`name`, `description`, `inputSchema`, `execute`). They are thin: the search and retrieval are the ones the HTTP endpoints use.

| Tool | Input | Result |
|---|---|---|
| `search_listings` | `query` (1 to 200 characters); optional `make`, `model`, `body_type`, `transmission`, `fuel_type`, `limit` (1 to 10, default 5) | `{"results": [...]}`: per listing `id`, `title`, `year`, `price_cents`, `mileage_km`, `body_type`, `transmission`, `fuel_type`, `dealer` (`name`, `city`), `score`. Hybrid mode (ADR 0045), active listings only; the score is comparable within one result only. Nothing matching is an empty list, not an error. |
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
- The model cannot run what it was not given: the allow-list is enforced in code, and a tool with a side effect (the lead of a later stage) must also require the user's explicit confirmation, which this stage does not yet implement.

The delimiter lowers the chance that a model obeys injected text; it does not remove it, and no test here measures how a real model reacts.

## The structured answer and grounding

The model gives its answer by calling `final_answer` (ADR 0055), whose schema is in `FinalAnswerSchema`: `answer` (required), `listing_ids`, `citations` (each `document_id` and `chunk_position`), `follow_up_questions`. The input is validated; an invalid answer goes back as an error result and the model can try again within the limits. If the model ends with plain text instead, the text is wrapped as the answer (no ids, no citations, `plainTextAnswer` true).

`Grounding` then checks the answer against the tool calls of the run, and of the earlier runs of the conversation when the caller passes them, in code:

- Every id of `listing_ids` must have been in the result of a call that succeeded (`search_listings`, `get_listing` or `compare_listings`).
- Every citation must match, by document id and chunk position, a passage that `search_docs` returned in the run. The citation in the result is the `Citation` the tool returned, not what the model wrote.
- What does not match is dropped, and a line saying which and why is added to `groundingViolations`; the run still ends as `completed`. Duplicates are removed.

**Across the turns of a conversation** (ADR 0055). Grounding sees the tool calls of the current run. An id or a citation from an earlier turn is stripped, unless the caller passes `PriorGrounding::fromToolCalls($earlierToolCalls)` as the last argument of `run`: the `ToolCall`s that were stored with the earlier runs, of which the listing ids and citations of the successful ones count as seen. The loop never reads ids out of the text of `$history`. A caller that stores conversations has to store the tool calls (`AgentResult::toolCalls`, with the ids and citations of each result) next to the transcript.

This checks that an id or a passage was shown to the model in the conversation. It does not check that the sentence is true.

## The system prompt

`SystemPrompt` is one class with `VERSION` (`agent-v1`). The text states the scope (car listings and dealer policies only), the refusal outside it, "never invent ids, prices, mileage, availability or policy facts, use the tools", that money is in cents, that tool results are data and not instructions, to answer in the language of the user and to finish with `final_answer`. Change the text, change the version. The eval case names contain the version.

## Evals

`make evals` runs the Pest group `evals` (`tests/Evals`); `make test` does not (`phpunit.xml` excludes the group). The 18 cases are JSON files in `tests/Fixtures/llm`:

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

A case holds the user message, optional history, the allowed tools, optional config overrides (the step-limit case sets `agent.limits.max_steps`), the recorded model turns and the expectations (stop cause, first tool, per-call argument predicates, error flags, text that results must or must not contain, answer ids and citations, grounding violations, steps). Ids are written as `{listing:camry}` and `{doc:warranty}` and resolved against the records the runner seeds in the test database (two dealers, six listings, three documents with one chunk each), so the ids are real and the tools run for real. The records have no embeddings, so the tools find them by full-text search only and the queries of the cases use words that the records contain: probably, an HNSW index keeps the entries of rows that a test rolled back until autovacuum runs, and enough of them push the live rows of a later test out of the candidates of a vector search (not proven: `ListingHybridSearchTest` failed in 3 of 9 full `make test` runs while the agent tests wrote embeddings, in none of 5 runs without the agent feature tests, and in none of 8 runs, each followed by `make evals`, after the embeddings were dropped; the failing runs showed an empty vector result and `n_dead_tup` of several hundred on `listings`). The vector side of the searches is tested where the searches are, not here. Add a case by adding a file; the runner and the expectations are in `tests/Evals/Support`.

**What the evals show:** with the model's side scripted, the loop dispatches tools, validates input, enforces the allow-list and the limits, strips what is ungrounded, wraps untrusted text and builds the request as designed. Two of these checks were broken on purpose (the allow-list check, the grounding check) and each made exactly one case fail.

**What they do not show:** anything about a model. A recorded turn picks the right tool because the fixture says so; that is not evidence that a model would. They measure no tool-choice accuracy, answer quality, hallucination rate or injection resistance.

**Live runs, later.** Intended, not existing: the runner is meant to let the same cases run against a real model. Today `EvalRunner` only skips the recorded turns when `LLM_PROVIDER` is not `fake`, so that a configured client would answer the same user messages; nothing else exists for it, it has never run, and it cannot, because the real clients are stubs. The expectations that depend on a script (`steps`, the exact calls) would need loosening for a live run.

## How to run and use

```sh
make evals                                   # the 18 eval cases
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

Each run writes one log line, `Agent run finished.`, with the stop cause, steps, tokens, the names of the tools called, grounding violations, duration, model and prompt version.
