# 0050. Of two overlapping chunks of one document in a result only the better ranked is kept

## Status

Accepted

## Date

2026-11-27

## Context

Chunks overlap by design (ADR 0049), so a question that matches the shared text ranks both neighbours. Both would reach the context an agent builds, which then holds the same sentences twice and has fewer places for other passages.

## Decision

- The `Retriever` walks the ranked chunks in order and drops a chunk when its character range overlaps the range of a chunk already kept from the same document. Chunks that only touch (the end of one is the start of the next), and chunks of different documents, are never dropped.
- The ranking asks for three times the limit (`OVERFETCH`), so dropping neighbours does not leave the result short as long as a kept chunk overlaps at most its two neighbours (each kept chunk then costs at most two of the fetched ones); the walk stops at the limit.
- The kept chunk is the better ranked one, not the one that holds the whole answer. The evaluation counts overlapping relevant chunks as one relevant passage (docs/rag.md), so it measures the retriever with this policy and is not punished for the duplicates it removes.

## Alternatives considered

- Merge overlapping neighbours into one longer passage: no text is lost and the passage is as long as the evidence, but its length is unbounded, its score is undefined and its citation would be a union of two chunks.
- Keep all and leave the duplicates to the caller: every caller has to do the same work.
- Drop by text similarity: costs more and finds the same pairs, since overlap is exactly shared text.

## Consequences

A lower ranked neighbour that holds the other half of an answer is lost: the retriever returns one chunk of the pair. Fewer than `limit` passages can come back although more chunks match: when a kept chunk overlaps more than two others (short sentences, a large overlap), when the fetched chunks are overlapping neighbours of one another, or when fewer chunks match than were asked for (a test pins that a limit of 3 over 12 overlapping sentences gives 2 or 3). The factor 3 is a constant, not a setting, until a measurement asks for one.

## Measurement

The cost of the policy was measured on the golden set (44 questions, 42 answerable, 54 documents, 502 chunks at 400:100, top 5, index scan), with de-duplication on (the code as it is) and off (the `overlapsKept` check skipped). The switch was a temporary patch for the measurement and is not in the code: there is no production use for turning de-duplication off. "Relevant text" is the union of the character ranges of the chunks that hold the answer (the relevance rules of docs/rag.md); "coverage" is the share of it that the returned passages cover. "Lost" counts a chunk that was relevant, is among the five chunks returned with de-duplication off, and is not fully inside the passages returned with it on.

| mode | de-dup | recall@5 | MRR@5 | nDCG@5 | document hit@5 | mean passages | relevant-text coverage |
|---|---|---|---|---|---|---|---|
| fulltext | on | 0.655 | 0.625 | 0.629 | 0.773 | 4.05 | 0.674 |
| fulltext | off | 0.723 | 0.659 | 0.672 | 0.773 | 4.30 | 0.741 |
| vector | on | 0.695 | 0.520 | 0.561 | 0.886 | 4.66 | 0.714 |
| vector | off | 0.695 | 0.519 | 0.561 | 0.886 | 4.77 | 0.729 |
| hybrid | on | 0.723 | 0.635 | 0.654 | 0.909 | 4.66 | 0.736 |
| hybrid | off | 0.723 | 0.636 | 0.655 | 0.864 | 4.77 | 0.746 |

Questions with relevant text lost by de-duplication: 4 of 42 in full-text (1052 characters in all), 3 in vector (950) and 3 in hybrid (795). With de-duplication, fewer than five passages came back for 15 questions in full-text and 5 in vector and in hybrid (of 44).

Reading: in the default hybrid mode the policy costs almost nothing that these metrics can see: recall is the same, MRR and nDCG differ by 0.001, relevant-text coverage by 0.010, three questions lose some relevant text (on average 265 characters, less than one chunk), and the document hit is higher with de-duplication (0.909 against 0.864) because the freed slots go to other documents. Full-text alone is different: with de-duplication its recall is 0.068 lower (about three questions of 44) and its coverage 0.067 lower, so there a kept, better ranked neighbour that lacks the answer does push out the chunk that holds it, which is the loss this ADR names. The result rests on 42 answerable questions, a lexical embedder and rule-based labels, and a difference of one question is 0.02 to 0.08 of recall, so the full-text difference is a few questions and the hybrid difference is inside the noise. The policy stays: hybrid is the default and shows no loss that matters; if full-text becomes a main mode, merging overlapping neighbours (the first alternative) is the next thing to measure.
