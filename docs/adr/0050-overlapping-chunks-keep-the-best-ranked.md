# 0050. Of two overlapping chunks of one document in a result only the better ranked is kept

## Status

Accepted

## Date

2026-11-27

## Context

Chunks overlap by design (ADR 0049), so a question that matches the shared text ranks both neighbours. Both would reach the context an agent builds, which then holds the same sentences twice and has fewer places for other passages.

## Decision

- The `Retriever` walks the ranked chunks in order and drops a chunk when its character range overlaps the range of a chunk already kept from the same document. Chunks that only touch (the end of one is the start of the next), and chunks of different documents, are never dropped.
- The ranking asks for three times the limit (`OVERFETCH`), so dropping neighbours does not leave the result short; the walk stops at the limit.
- The kept chunk is the better ranked one, not the one that holds the whole answer. The evaluation counts overlapping relevant chunks as one relevant passage (docs/rag.md), so it measures the retriever with this policy and is not punished for the duplicates it removes.

## Alternatives considered

- Merge overlapping neighbours into one longer passage: no text is lost and the passage is as long as the evidence, but its length is unbounded, its score is undefined and its citation would be a union of two chunks.
- Keep all and leave the duplicates to the caller: every caller has to do the same work.
- Drop by text similarity: costs more and finds the same pairs, since overlap is exactly shared text.

## Consequences

A lower ranked neighbour that holds the other half of an answer is lost: the retriever returns one chunk of the pair. With heavy overlap and a large limit fewer than `limit` passages can come back although more chunks match (a test pins that a limit of 3 over 12 overlapping sentences gives 2 or 3). The factor 3 is a constant, not a setting, until a measurement asks for one.
