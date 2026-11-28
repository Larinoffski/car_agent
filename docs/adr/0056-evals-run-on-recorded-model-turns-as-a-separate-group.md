# 0056. Evals run on recorded model turns, as a separate group

## Status

Accepted

## Date

2026-11-28

## Context

The loop, the tools, the validation, the limits and the grounding need tests that exercise them together, against real rows, and that read like behaviour: given this question, the agent chooses this tool with these arguments and ends with these ids. There is no real LLM client (`AnthropicLlmClient` and `OpenAiLlmClient` throw) and no key. The tests of the normal run must stay fast, deterministic and free of secrets (ADR 0012).

## Decision

- The cases are data: one JSON file per case in `tests/Fixtures/llm/`, named by the case id. A case holds the user message, optional history, the allowed tools, optional config overrides, the recorded model turns (the `LlmResponse` sequence in a small JSON form: stop reason, usage, text and `tool_use` blocks) and the expectations: stop cause, the first tool, the tool calls with argument predicates (`eq`, `lte`, `gte`, `present`, `absent`), error flags and text that results must or must not contain, the listing ids and citations of the answer, grounding violations, steps. Listing and document ids are written as placeholders (`{listing:camry}`) that the runner resolves against the records it seeds, so expected ids are real. An unknown key in a case or in the expectations is an error.
- The runner (`tests/Evals/Support`) seeds a small world (two dealers, six listings, three documents with one chunk each, one listing whose description tries to close the data delimiter), without embeddings, resolves a case, replays its turns through `FakeLlmClient` and runs the real `AgentLoop` with the real tools against the database. When `LLM_PROVIDER` is not `fake` it does not push the turns, so the same cases and expectations can later run against a live client; that path exists only as that one condition and has not been run.
- The evals are the Pest group `evals` in `tests/Evals`, excluded by `phpunit.xml`, so `make test` does not run them and `make evals` runs only them. The harness itself (placeholders, turn decoding, expectation matching, fixture well-formedness) has ordinary tests in `tests/Unit/Agent`, which `make test` runs.
- The name of every eval case contains `SystemPrompt::VERSION`, so a report states which prompt it ran against.
- There are 18 cases: each tool chosen correctly, search then `get_listing`, search then compare, a docs answer with a citation, listings and documents in one response, recovery from a tool error, a call rejected by schema validation, a call to a tool outside the allow-list, the step limit, a plain-text answer, an ungrounded id and citation stripped, a refusal without tools, the untrusted-data delimiter, a compare with an unknown id, and a follow-up with history.

## Alternatives considered

- Live evals against a provider now: no client and no key exist, and a stub that pretended would produce numbers about nothing.
- Evals in the normal run: they are fast and deterministic, but they are a different kind of test (cases and expectations as data) and a live run of the same cases will not be, so they get their own entry point from the start.
- Hand-written Pest tests per scenario: the scenarios would be code, not data, and could not be pointed at a live client.
- A mocked database: the point is that ids, scores and caps come from the real tools.
- Embed the seeded rows: the tools would then also exercise the vector side, which the tests of the searches cover; the evals check the loop, so they stay without embeddings (a vector search over rows that earlier tests rolled back is kept exact by `tests/Pest.php`, see docs/agent.md). The vector side is covered by the tests of the searches.

## Consequences

The evals show that the loop and the tools behave as designed when the model behaves as scripted: tool dispatch, validation, the allow-list, the limits, the grounding, the data delimiter and the shape of what reaches the model. They show nothing about a model: a recorded turn chooses the right tool because the fixture says so. They would catch a regression in our code (mutating the allow-list check or the grounding check each fails one case) and they would not catch a prompt that makes a real model choose badly. Measuring that needs a real client and recorded or live runs of the same cases, scored on tool choice and arguments.
