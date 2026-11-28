# 0059. A rule-based stand-in model for local demonstrations

## Status

Accepted

## Date

2026-11-28

## Context

`LLM_PROVIDER` defaults to `fake` (ADR 0022), which replays a scripted queue and, with an empty queue, answers a fixed text. That serves tests, but the chat endpoints cannot be tried by hand with it: whatever the user types, the answer is the same sentence, no tool runs, nothing is grounded and no lead can be proposed. There are no provider keys, and the real clients are stubs.

## Decision

- One more driver, `LLM_PROVIDER=rule_based`, bound in `SharedServiceProvider` like the others; the default stays `fake`. The class is `App\Modules\Agent\Llm\RuleBasedLlmClient`, in the `Agent` module because it knows the agent's tools.
- It is a mock, not a model: it understands no language. It reads the last message of the user with regular expressions for a few English keywords and numbers, and asks for one tool call: contact, book or reserve with `listing <id>` and an email gives `create_dealer_lead`; compare with two to four ids gives `compare_listings`; a policy word (warranty, financing, trade-in, service, return) gives `search_docs`; a message that is just a listing id gives `get_listing`; anything else gives `search_listings` with the text. After the tool results of the turn it calls `final_answer` with a text that lists what the tools returned, and the ids and citations found in those results. A rule whose tool is not offered is skipped.
- It holds no state: the answer is a function of the request. It is deterministic, reports zero token usage, and gives every tool use an id that is unique in the conversation.
- Its class docblock, `docs/agent.md` and the README say what it is. It exists so that the HTTP flow, the storage of conversations, the grounding and the confirmation of a lead can be demonstrated end to end. It says nothing about how a real model behaves and is not used by the evals, which replay recorded turns.
- Switching drivers needs the variable in the container: for a committed environment it goes into the committed environment file of that environment, edited by the developer.

## Alternatives considered

- Make the `fake` driver smarter with an empty queue: the test double would grow behaviour that tests then depend on by accident, and `fake` would stop being a plain script.
- Wait for a real provider: the chat flow could not be demonstrated or checked through nginx until then.
- A small language model run locally: a new heavy dependency and a model whose choices are no more checkable than a real one's.
- A recorded conversation replayed by the HTTP client: it would not react to what the user types.

## Consequences

The whole chat flow can be tried with `curl` and no key. The driver can mislead if mistaken for a model: it picks tools by keywords, repeats listing titles, and cannot answer a question the tools did not return text for. It is an extra class to keep in step with the tool names and the shapes of tool results; its unit tests pin those shapes.

The binding refuses to resolve the stand-in when the environment is `production` (a `LogicException`), so a misconfigured deployment fails loudly instead of answering with a mock.
