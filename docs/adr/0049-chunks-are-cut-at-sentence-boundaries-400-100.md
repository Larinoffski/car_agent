# 0049. Documents are cut at sentence boundaries into chunks of 400 characters with an overlap of 100

## Status

Accepted

## Date

2026-11-27

## Context

The size and the overlap of the chunks decide what the retriever can find and how much text an answer is built from. A chunk that is too small cuts a fact in two; one that is too large dilutes the match and fills the context with text that does not matter. The documents are 2300 to 3200 characters (54 documents, 154,813 characters). The embedder is a fake that hashes words, so the numbers below say how a lexical retriever reacts, not how a semantic one would.

## Decision

- `Chunker` splits a body into sentences (a word that ends with `.`, `!` or `?`, or a blank line, ends one) and packs whole sentences greedily up to `knowledge.chunking.size` characters. A sentence longer than the size is cut into groups of whole words. A word is a run of non-white-space characters and is never cut: a word longer than the size becomes a chunk of its own that exceeds it. The next chunk starts at the earliest sentence that begins at most `knowledge.chunking.overlap` characters before the end of the previous chunk and leaves room for the next sentence, so the overlap is whole sentences, possibly none. Offsets are in characters (ADR 0048). It is a pure function.
- The defaults are size 400 and overlap 100 (`KNOWLEDGE_CHUNK_SIZE`, `KNOWLEDGE_CHUNK_OVERLAP`). A document is cut again at the next `knowledge:index` when they change (ADR 0048).
- The choice comes from `make rag-eval ARGS="--sweep=..."` on the golden set of 44 questions (docs/rag.md has every table). Hybrid retrieval, overall, top 5, OR parser and RRF k 10 (the settings of ADR 0052):

| size | overlap | chunks | avg chars | answerable boundary questions (of 10) | recall@5 | MRR@5 | nDCG@5 | document hit@5 |
|---|---|---|---|---|---|---|---|---|
| 200 | 50 | 1067 | 151 | 6 | 0.636 | 0.598 | 0.608 | 0.909 |
| 400 | 0 | 470 | 328 | 8 | 0.689 | 0.569 | 0.595 | 0.818 |
| **400** | **100** | 502 | 336 | 8 | 0.723 | 0.635 | 0.654 | 0.909 |
| 800 | 100 | 243 | 663 | 10 | 0.740 | 0.523 | 0.569 | 0.864 |
| 1600 | 200 | 127 | 1303 | 10 | 0.756 | 0.571 | 0.613 | 0.932 |
| 4000 | 0 | 54 | 2867 | 10 | 0.983 | 0.749 | 0.797 | 1.000 |

  400 with 100 has the best MRR and nDCG of the sizes up to 1600, also with RRF k 60, and it beats 800 with 100 with the AND parser (MRR 0.559 against 0.456); a passage is about 340 characters. Larger chunks have a higher recall, and whole documents the highest of all, but the pool they are drawn from is smaller, so a random ranking already scores 0.49 at 1600 and 0.70 at 4000 against 0.20 at 400: recall does not compare across sizes without the chance column. The evidence is a few questions wide (one question is 0.1 of the recall of a class of 10) and the choice was made on the questions it is reported on.

## Alternatives considered

- Fixed windows of characters: simple, but cuts sentences and words.
- One chunk per paragraph: the paragraphs here are 100 to 429 characters (average 295), but real documents have paragraphs of any length; a size limit has to exist anyway.
- Token-based sizes: the fake embedder has no tokenizer, and characters are what the citation offsets use.
- Semantic chunking by embedding similarity: needs an embedder that has semantics.
- 800 or 1600: higher recall, lower MRR, two to four times the text per passage; defensible if answers need long context.

## Consequences

About three quarters of neighbouring chunks overlap (332 of 448 pairs at 400:100), which is why overlapping results are reduced (ADR 0050). A boundary fact is not guaranteed to be whole in one chunk: two of the ten boundary questions have no chunk with the whole answer at 400:100. A full stop inside an abbreviation ends a "sentence" early. Text without spaces (scripts written without them) is one long word. Changing the size re-embeds the documents (about 1 s for 54 documents locally).
