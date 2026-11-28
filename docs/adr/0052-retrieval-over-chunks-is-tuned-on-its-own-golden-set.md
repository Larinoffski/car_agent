# 0052. Retrieval over chunks is measured on a golden set of its own, and its parser and RRF constant cite the numbers

## Status

Accepted

## Date

2026-11-27

## Context

ADR 0047 measures listing search with a rule-based golden set. Questions to dealer documents are different: natural sentences rather than keywords, answers that are a passage rather than a row, and filters by dealer and topic. The parser and RRF constant measured for listings (`websearch`, k 60) need not carry over.

## Decision

- The golden set is `resources/retrieval/knowledge-golden-queries.json`: 44 questions in four classes, `fact` (12; shares words with the document, figure included), `paraphrase` (10; no shared stemmed word with the relevant document, scoped to the dealer, proved by `GoldenSetFileTest`), `filtered` (12; a generic question scoped by dealer, topic or both) and `boundary` (10; the answer needs both halves of a sentence that a paragraph break cuts in two). A rule gives the relevant chunks: dealer and topic when named, and strings the chunk must contain, all of them (`boundary` needs two). The rules name figures the seeder writes for seed 1.
- The metrics are those of ADR 0047 at 5: recall@5, MRR@5, nDCG@5, from the shared functions. Overlapping relevant chunks are one relevant passage; a retrieved chunk counts as the passage it belongs to, once. A question whose answer no chunk holds is counted as unanswerable and scores 0. The document hit rate, whether a relevant document is among the five whatever its chunk, is reported beside them, and so is the expected score of a random ranking of the chunks that pass the same filters (`chance`), because a question scoped to a handful of chunks scores well by chance.
- The full-text parser is `or` (`knowledge.retrieval.parser`): on the 44 questions at 400:100 the AND parser (`websearch`) left 34 without a full-text match and scored recall 0.205 in full-text mode against 0.655 with `or` (0.273 against 0.750 at 800:100); in hybrid mode at 400:100 MRR is 0.559 with `websearch` and 0.635 with `or`. This reverses the choice for listings (ADR 0046), whose short keyword queries make AND the better default.
- The RRF constant is 10 (`knowledge.retrieval.rrf_k`) and the depth 50 (`knowledge.retrieval.candidates`). At 800:100 k 60 scored hybrid recall 0.626 and k 1 to 10 0.740 to 0.774; at the chosen chunking of 400:100 every k from 1 to 60 scores within 0.01 of the others (recall 0.723, MRR 0.634 to 0.644), so k did not matter once the chunks were small. 20 and 50 candidates score the same and 10 scores 0.023 lower in recall.

## Alternatives considered

- Reuse the listing parameters (`websearch`, k 60): consistent, and measurably worse on questions in sentences.
- A held-out half of the questions: more honest about overfitting, and 22 questions per half would have no statistical meaning.
- Human or model-written labels: not available, as in ADR 0047.

## Consequences

The parameters were chosen on the questions they are reported on; read the numbers as a comparison of configurations on synthetic data over a lexical embedder, not as a forecast. The `fact` and `filtered` rules reuse the seeder's phrases and a figure from the question, which flatters lexical search, and on them hybrid scores below full-text alone in MRR. The golden set is coupled to the seeder: a change to the prose or to the figures can leave a question without a relevant document, which the command reports as an error. Replacing the fake embedder means repeating the evaluation with the same command.
