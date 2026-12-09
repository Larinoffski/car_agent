# 0055. The structured answer is a terminal tool, and grounding is checked in code

## Status

Accepted

## Date

2026-11-28

## Context

The caller of a run needs more than text: the listings the answer recommends, the document passages it relies on, the questions it asks back. A model can name an id it never saw or cite a passage it did not retrieve, and a user would then be shown a listing that does not exist or a policy that was never read. Asking the model to be careful is not a check.

## Decision

- The structured answer is produced by one mechanism: the model calls the terminal tool `final_answer`, whose JSON Schema (`FinalAnswerSchema`) has `answer` (required, 1 to 4000 characters), `listing_ids` (at most 10), `citations` (at most 5, each `document_id` and `chunk_position`) and `follow_up_questions` (at most 3). The tool is always offered and is not a registry tool: the loop handles it, and calling it ends the run. Its input is validated like any tool input; an invalid answer goes back as an error result and the model may try again, within the limits.
- When the model ends its turn with plain text instead, the loop wraps the text as the answer with no ids and no citations and marks the result `plainTextAnswer`. Empty text is no answer and gives the fallback, with the stop cause `empty_response`.
- If `final_answer` shares a response with other tool uses, the answer wins and the others are not run (they are answered as not run).
- Grounding is done by `Grounding` after validation, from the tool calls of the run: a listing id of the answer must have been in the result of a call that succeeded (any of the three listing tools), and a citation must match a passage that `search_docs` returned in the run, by document id and chunk position. The evidence is the tool calls of the run and, when the caller passes them, those of the earlier runs of the conversation (see below). Ids and citations that do not are dropped from the answer and one line each is recorded in `groundingViolations`. A kept citation is the `Citation` the tool returned, not the object the model wrote, so offsets and the content hash cannot be forged by the model.
- The answer in the result is therefore always grounded: callers read `AgentResult::answer` and never the raw input of `final_answer`.

- Grounding sees the tool calls of the current run only, unless the caller passes the earlier ones: `AgentLoop::run(..., ?PriorGrounding $prior)`. `PriorGrounding::fromToolCalls($calls)` takes the `ToolCall`s stored with the earlier runs and keeps the listing ids and citations of the successful ones. The loop does not parse ids out of the text of the history: that text was written by a model or taken from a listing, a stored tool call is what a tool returned. Without a `PriorGrounding`, an id or a citation from an earlier turn is stripped from the answer even when the history holds the tool results that produced it. The caller that persists a conversation must therefore persist the tool calls (id, name, input, result content, error flag, listing ids, citations) with each run and rebuild them for the next one.

## Alternatives considered

- Ask the provider for JSON output without a tool: the mechanisms differ per provider; every provider supports tool calling, and the contract of ADR 0032 already has it.
- Parse JSON out of the final text: fragile, and a malformed answer cannot be sent back to the model as an error.
- A model-written citation passed through: its offsets and hash would be whatever the model wrote.
- Reject the whole answer on a violation: the user would get nothing for one bad id, while the text is usually fine; dropping and recording keeps the answer and makes the violation visible to the log and the evals.
- Read ids out of the tool-result messages of the history: parsing JSON from message text couples the loop to the encoding of every tool and trusts text that a replayed history may have altered.
- Check the text of the answer against the tool results (is "five years" in a passage): needs entailment, which is a model's job and unmeasured here.

## Consequences

An id or a citation in the structured answer was shown to the model in this run. That does not make the sentence around it true: the text can still misstate a price that the tool returned correctly, and nothing in the loop checks that. A violation is a signal worth counting (the log line of the run holds it) but the loop does not retry on it. A listing the user names in the question and the model recommends without any tool having returned it is dropped, by design.
