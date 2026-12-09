# 0072. An LLM is used only where deterministic code cannot do the task

## Status

Accepted

## Date

2026-11-30

## Context

The project has an agent that talks to a language model, and a lot of machinery around it that does not. Without a stated rule, each new feature invites the same question: can the model do this? Often it can, and often it should not: a model is slower, costs money per call, is not deterministic, and can be steered by text in the data it reads. The reader of this repository (an engineer judging whether AI is used where it pays and plain engineering where that is better) needs the boundary in one place, with the evidence for each line of it.

No real model exists in this repository. `LLM_PROVIDER` defaults to `fake`, the Anthropic and OpenAI clients are stubs that throw, the embedder is a feature-hashing one, and the translator is a glossary ([agent.md](../agent.md), [retrieval-eval.md](../retrieval-eval.md), [multilingual.md](../multilingual.md)). So the boundary below is a statement about the design and the tested code. It is not a claim about how well any model performs.

## Decision

**Rule.** An LLM is used only where the task needs language understanding or generation that deterministic code cannot give. It is never the authority for facts, permissions, money, identity or side effects: for those, code decides and the model's output is a request that code checks.

**Where code decides, and the evidence:**

- **Structured filtering, sorting and pagination of listings: SQL.** `ListingController::index` builds the query with equality and range filters, three sort orders and cursor pagination; the indexes were chosen from `EXPLAIN (ANALYZE, BUFFERS)` plans before and after each candidate (ADR 0070, [db-performance.md](../db-performance.md)). The deep cursor page was fixed by a row-comparison bound in the query: 100022 rows read and 133.3 ms without it, 21 rows and 0.017 ms with it (median of 15 runs, 200000 listings, `docs/db-performance.md`).
- **Exact and keyword matching: full-text search.** `ListingFullTextSearch` ranks by `ts_rank` over `listings.search_vector` (ADR 0046). On the `keyword` class of the golden set, full-text recall@10 is 1.000, vector 0.915 and hybrid 0.992 ([retrieval-eval.md](../retrieval-eval.md), "Results with the chosen settings"). That document says the keyword score is partly an artefact of how the labels were written (the relevance rule is the query's own words), so it is not a finding by itself. The class where the labels are not the query: `attribute_feature`, full-text 0.862, hybrid 0.831, vector 0.523. Overall, full-text and hybrid tie at recall@10 0.706. Hybrid search (ADR 0045) does not add recall on this data. It adds robustness: 0 empty results over 47 queries against 12 for full-text with AND semantics. Whether that makes it the better default depends on queries the golden set does not contain.
- **Change detection and idempotency: hashes and unique keys.** What needs re-embedding is decided by `embedding_hash`, SHA-256 over the model string and the text (`App\Shared\Embedding\EmbeddingHash`, `tests/Unit/Shared/EmbeddingHashTest.php`; ADR 0043). What needs re-translating is decided by `ListingTranslationText::sourceHash`. What needs re-chunking is decided by the document's `content_hash` (ADR 0048, `tests/Feature/Knowledge/IndexDocumentsTest.php`). A row edited while its text was being embedded or translated is skipped and picked up on the next run (`tests/Feature/Listings/EmbedListingsJobTest.php`, `TranslateListingsJobTest.php`). A duplicate `lead.created` event is recognised by the unique key `(consumer, event_id)` of `processed_events` (ADR 0069, [events.md](../events.md), `tests/Feature/Events/NotifyDealerTest.php`). None of it uses similarity or a model.
- **Grounding of an answer: set membership in code.** `App\Modules\Agent\Answer\Grounding` keeps a listing id only if a tool of the run (or of an earlier turn, passed in) returned it, and a citation only if its document id and chunk position match a passage `search_docs` returned. The rest is dropped and recorded as a violation (ADR 0055, `tests/Unit/Agent/FinalAnswerTest.php`, `tests/Unit/Agent/AgentLoopTest.php`). This checks that an id was shown to the model; it does not check that a sentence is true ([agent.md](../agent.md)).
- **Permissions and side effects: allow-list, schema, explicit confirmation.** A run may call only the tools of its allow-list (`ToolExecutor`, `tests/Unit/Agent/ToolExecutorTest.php`: "never executes a tool outside the allow-list"). Tool input is validated against a JSON Schema before the tool runs (`InputValidator`, `tests/Unit/Agent/InputValidatorTest.php`). `create_dealer_lead` only proposes; a lead is created in one place, `PendingActionService::confirm`, reached only by the user's own confirm call (ADR 0058; `tests/Feature/Agent/LeadConfirmationTest.php` includes a test that searches `app/` for any other code that creates a lead, and tests that a model saying "the user confirmed" or a text in a listing or document creates none). The lead's email must appear in a message the user wrote in the conversation (`tests/Feature/Agent/CreateDealerLeadToolTest.php`: "rejects an email that the user never wrote").
- **Arithmetic and comparison: code.** `compare_listings` computes `lowest_id`, `highest_id` and `delta` for price, mileage and year in `CompareListingsTool`, not the model (`tests/Feature/Agent/ListingToolsTest.php`: "compares listings side by side with the computed differences"). Cost is integer micro-units in `LlmPricing` (`tests/Unit/Shared/LlmPricingTest.php`); the conversation cost ceiling and the loop limits (model calls, token budget, wall-clock time) are checked in code (ADR 0066, `tests/Feature/Agent/CostLimitTest.php`, [agent.md](../agent.md)).
- **Language detection for routing a search: a heuristic.** `LanguageDetector::detect` counts stop words, car words and language-specific letters and answers English when unsure (ADR 0063). Its documented failure modes are pinned by `tests/Unit/Agent/LanguageDetectorTest.php` ("is wrong on short or mixed text, as documented"): a French or Spanish query whose words are not in its lists reads as English (`hybride` alone gives `en`, so does `Toyota RAV4 2019`); a name with a diacritic reads as French (`Citroën C3`); a tie between French and Spanish gives English; mixed text is decided by counting (`show me un coche` gives English). The cost is a search in the wrong language, not a wrong answer: the tool result says which language was searched and the model can search again with `language` set. No accuracy figure was measured.
- **Retries, fallback, timeouts, cost ceilings: code around the model.** `ResilientLlmClient` retries typed provider failures with a capped, jittered backoff and then tries one fallback model, within a deadline (ADR 0065, `tests/Unit/Shared/ResilientLlmClientTest.php`). A run that hits a limit ends with a fixed fallback answer, not an exception and not a prompt asking the model to hurry.

**Where the model is used:**

- Choosing a tool and its arguments from free text, and composing the final answer in the user's language through `final_answer`. This is the task that deterministic code cannot do for open questions.
- The answer judge (`AnswerJudge`, ADR 0067): plumbing only. Recorded verdicts are read, validated and classified; no judge model has scored a real answer here, and `agent.judge.pass_score` is a placeholder.

**What is still a stand-in. None of it is a measured model result:**

- The model: `FakeLlmClient` (scripted turns, used by the loop tests and `make evals`) and `RuleBasedLlmClient` (regular expressions over English keywords; resolving it throws in `production`; ADR 0059). The evals check the loop, tools, validation, limits and grounding, not how a model behaves.
- The embedder: `FakeEmbedder`, feature hashing of words, 256 dimensions. "Vector" closeness is lexical.
- The translator: a glossary, a mock of machine translation (ADR 0062). The French and Spanish numbers say nothing about translation quality.
- The prices in `config/llm.php` are placeholders.

## Alternatives considered

- **The model writes the SQL filters (or a filter DSL) from the question.** Handles any phrasing, but the model would be the authority over what is queried. The filters of this API are a fixed, validated set (`ListingSearchFilters`, the tool's JSON Schema), the plans of that set are measured, and a model-written predicate has no plan evidence and is a path for injected text from listing descriptions into queries. Rejected. The model still chooses the filter values, which code validates.
- **LLM re-ranking or query rewriting on every search.** Might help paraphrase queries. Rejected for now: an extra model call per search, which adds latency and cost, and nothing here could measure the benefit, because there is no real model. Hybrid fusion (ADR 0045) is deterministic, and on the measured data it ties full-text overall.
- **An LLM decides when a lead is confirmed ("the user said yes").** Natural in a chat. Rejected: confirmation would then be text, and text can come from a listing, a document or a prompt injection. A lead exists only after the user's HTTP call (ADR 0058).
- **An LLM-based language identifier, or a library.** Rejected in ADR 0063: the fallback answer must work when the model failed, and a package for three languages and short queries was not justified.
- **Embedding similarity to decide what changed.** Rejected: a hash answers "is this exactly the text that was embedded" with no false match; similarity answers a different question and costs an embedding call to ask.

## Consequences

- Facts, permissions and money do not depend on model behaviour, so they are covered by ordinary tests that need no model. The price is that the rule is only as good as the code checks: grounding shows that an id was returned by a tool, not that the sentence is true, and the confirmation protects against a lead nobody asked for, not against a user who confirms the wrong thing.
- **Paraphrase queries fail in every search mode with the lexical stand-in embedder.** On the 11 `paraphrase` queries, recall@10 is 0.000 in full-text mode (all 11 empty) and 0.036 in vector and hybrid mode, against about 7 % for a ranking with no information ([retrieval-eval.md](../retrieval-eval.md), "Reading the numbers"). This is where a real semantic embedder, not more rules, would be the right tool, and the golden set already has the queries to measure it (`make retrieval-eval` after changing `EMBEDDING_PROVIDER`).
- The heuristic language detector will keep misreading short queries; a `lang` field on the chat request is the recorded option if that proves too costly (ADR 0063).
- The line moves when a real model exists: if one is measured to rewrite queries or re-rank better than the deterministic path, that is a new ADR with the numbers, not an edit of this one.
