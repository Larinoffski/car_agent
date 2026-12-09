# 0067. LLM-as-judge is plumbing until a real provider exists

## Status

Accepted

## Date

2026-11-29

## Context

The evals check the loop on recorded model turns (ADR 0056); they cannot say whether a free-text answer is good. A judge model that scores an answer against a rubric is the usual tool. There is no real model and no key, so a judge can be built and wired but not calibrated. ADR 0056 is accepted and one ADR holds one decision (ADR 0008), so the judge gets an ADR of its own and does not amend 0056.

## Decision

- `App\Modules\Agent\Judge\AnswerJudge` sends the question, the answer and a rubric to the `LlmClient` (model `agent.judge.model`) with one tool, `submit_verdict`, and reads a structured verdict: an integer `score` from 1 to 5 and one to five `reasons`, validated against a JSON Schema with the same `InputValidator` as the tools. A reply that does not fit (no tool call, another tool, a score out of range, an extra property) is an `InvalidVerdict`, an error and never a pass. A provider failure goes through as the `LlmException` it is. The call is traced with the purpose `judge`.
- `agent.judge.pass_score` (4) turns a score into pass or fail. It is a placeholder, not calibrated.
- Three recorded cases in `tests/Fixtures/judge` (a pass, a fail, a malformed verdict) run in the `evals` group (`tests/Evals/JudgeEvalsTest.php`).
- **This proves the plumbing and nothing else.** The verdicts are recorded fixtures and scripted replies; no judge model has scored a real answer here, the system prompt of the judge and the rubrics are untested against a model, and the judge has not been compared with human scores. The class docblock, `docs/agent.md` and this ADR say so, and a score must not be quoted as a measure of answer quality until that has been done.

## Alternatives considered

- Wait until a real provider exists: the schema validation, the error handling and the tracing would be written under pressure; they can be tested now.
- A verdict in free text parsed with a regular expression: fragile, and an unparsable reply could be misread as a pass; a schema makes the failure explicit.
- Judge with the rule-based stand-in: it understands no language (ADR 0059), so its "scores" would be noise presented as signal.
- Amend ADR 0056: ADR 0008 forbids bundling decisions in one file.

## Consequences

The judge can be pointed at a real provider by configuration once an adapter exists, and the first thing to do then is to score a set of answers by hand and compare. Until then it is untrusted infrastructure: a green judge eval says the verdict was read and classified correctly, not that any answer is good. The judge's request puts the answer between tags and tells the model to grade it, not obey it; whether a real model resists an answer that talks to it has not been tested.
