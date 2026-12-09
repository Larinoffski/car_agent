# Retrieval over dealer documents (RAG: the R)

Dealer documents (warranty, trade-in, financing, service and returns policies) are cut into chunks, the chunks are embedded, and `GET /api/v1/knowledge/search` returns the passages that best match a question, each with a **citation** that locates it in its document. This is the retrieval half of retrieval-augmented generation; the generation step, an agent that reads the passages and answers, is a later stage. Decisions: ADR 0048 to 0052.

**The embedder is the fake one** (`App\Shared\Embedding\FakeEmbedder`): deterministic feature hashing of the words of a text into 256 dimensions, stop words included. Its closeness is lexical, not semantic. **The labels are rule-based and the corpus is synthetic and tiny**: 54 documents of 12 dealers, 154,813 characters, 502 chunks at the chosen settings, 44 golden questions. Read every number below with that in mind (see "What the numbers show and do not show").

## The pipeline

```
dealer_documents ──knowledge:index──▶ Chunker ──▶ document_chunks ──▶ Retriever ──▶ passages + citations
 (body, topic)      hash check        sentences,    content, offsets,   full-text list         GET /api/v1/knowledge/search
                    atomic replace    size, overlap embedding, tsvector + vector list, RRF
```

1. **Ingest.** `make seed-docs` (`php artisan knowledge:seed`) writes synthetic documents for a seeded subset of the dealers (the dealers of `make seed` must exist): `--dealers` (default 12, at most 25), `--seed` (1), `--force` (needed outside local and testing). It deletes all documents and their chunks first. Every selected dealer gets a warranty, a trade-in, a financing and a service document, every second one also a returns policy: 54 documents of 2324 to 3208 characters, in 9 or 10 paragraphs of 100 to 429 characters. The figures of a topic (warranty months and km, trade-in bonus, financing rates, opening hours, return window) are drawn without replacement, so no two documents of a topic share them and a question that names them has one right document. One sentence per document is cut in two by a paragraph break, the way text extracted from a PDF often is; it carries a figure and is what the `boundary` questions ask about. The same seed gives the same documents (tested, also against the clock). The prose is templates with the dealer's figures filled in, so documents of one topic share most of their words.
2. **Chunk.** `App\Modules\Knowledge\Chunking\Chunker` is the only place that decides where a chunk starts and ends (ADR 0049). It packs whole sentences into chunks of at most `knowledge.chunking.size` characters (400) and starts the next chunk at the earliest sentence that begins at most `knowledge.chunking.overlap` characters (100) before the end of the previous one. A blank line also ends a sentence. A sentence longer than the size is cut into groups of whole words; a word is never cut, so a word longer than the size is a chunk of its own that exceeds it. A document shorter than the size is one chunk, an empty or white-space body has none. Offsets are in **characters** (code points), not bytes: `mb_substr($body, $start, $end - $start) === $content`, and in PostgreSQL `substr(body, start_offset + 1, end_offset - start_offset) = content`; the tests check both with multi-byte text.
3. **Embed and store.** `make index-docs` (`php artisan knowledge:index`, `--all` forces everything) is idempotent at two levels, by hash (ADR 0048). A document is cut again only when the SHA-256 of its body (computed from the body, so an edit made in the database counts) or the `size:overlap` it was cut with differs from what `dealer_documents.content_hash` and `chunked_with` recorded. The chunks of a changed document are replaced in one transaction. A chunk is embedded only if no stored vector has the same text and model (`embedding_hash`, as for listings, ADR 0043): a changed document keeps the vectors of its unchanged chunks, a new model re-embeds every chunk without re-cutting. Nothing is locked while the embedder works. It prints `Documents: chunked, refreshed, unchanged, skipped` and `Chunks: embedded, reused, unchanged, empty`.
4. **Retrieve.** `App\Modules\Knowledge\Retrieval\Retriever::retrieve($question, $limit = 5, $dealerId = null, $topic = null, $mode = Hybrid)` (below).
5. **Cite.** Every `Passage` carries a `Citation`: document id and title, dealer id, topic, chunk position, the character offsets of the passage in the body, and `content_hash`, the SHA-256 of the body the chunk was cut from. A client can check a passage against the stored document; the endpoint test and the verification below do. The citation is valid for the body with that hash: a document edited after indexing keeps returning its old chunks until `make index-docs` runs again, and a `content_hash` that differs from the hash of the body the client holds marks the citation stale.

Tables: `dealer_documents(id, dealer_id, topic, title, body, content_hash, chunked_with, timestamps)` and `document_chunks(id, document_id, position, content, start_offset, end_offset, embedding vector(256), embedding_model, embedding_hash, embedded_at, search_vector)`; the HNSW index `document_chunks_embedding_hnsw` (`m` 16, `ef_construction` 64, as for listings), the GIN index `document_chunks_search_vector_gin`, `(document_id, position)` unique, chunks deleted with their document.

## Retrieval

`Retriever` ranks chunks with `App\Shared\Search\PostgresRankedSearch` (ADR 0051) and loads them with one query for the chunks (never `embedding` or `search_vector`) and one for their documents (never `body`), however many passages there are. `knowledge.retrieval.*` in `config/knowledge.php` holds the settings; the HNSW query-time settings are those of `config/vector.php` (ADR 0044).

| Mode | List | Score |
|---|---|---|
| `fulltext` | chunks whose `search_vector` matches the question, by `ts_rank` | text rank, positive, not bounded by 1 |
| `vector` | chunks nearest to the question embedding | cosine similarity, 0 to 1 |
| `hybrid` (default) | the two lists, each cut to `candidates` (50), fused with Reciprocal Rank Fusion `sum of 1 / (k + rank)`, k 10 | fused score, at most `2 / (k + 1)` |

- The full-text parser is `or` (any term; chunks with more of the terms rank higher), not the AND of listing search: questions are sentences, and with AND most of them match nothing (below, ADR 0052).
- A question without full-text terms is answered from the vector list, one whose embedding is a zero vector from the full-text list, one that is both gives nothing. A chunk without an embedding is found by full-text only.
- **There is no similarity threshold.** The vector list always holds the nearest chunks, however far, so `vector` and `hybrid` return something for any question that has a word. The retriever gives no "nothing relevant" signal; a caller that needs one has to decide on a score (the scores are comparable within one result only), and nothing here measures where such a cut would lie.
- **Overlapping chunks** of one document are reduced to the better ranked one (ADR 0050); chunks that only touch, and chunks of different documents, are kept. The ranking asks for three times the limit so that the reduction does not leave the result short, which holds while a kept chunk overlaps at most its two neighbours; a result can still have fewer than `limit` passages. What the reduction costs was measured (ADR 0050, "Measurement"): in `hybrid` recall@5 is the same with and without it (0.723), MRR and nDCG differ by 0.001 and three questions of 42 lose some relevant text (795 characters in all); in `fulltext` alone recall is 0.068 lower with it (0.655 against 0.723) because a better ranked neighbour that lacks the answer can push out the chunk that holds it. The policy is kept, since hybrid is the default and shows no loss that matters.
- Vector and hybrid retrieval are PostgreSQL-specific and fail with a `RuntimeException` under another `VECTOR_STORE` (ADR 0045, 0051); full-text works under any.
- `limit` is 1 to 20 (default 5).

### The endpoint

```sh
curl 'http://127.0.0.1:8080/api/v1/knowledge/search?q=What+is+the+deductible+for+each+approved+repair+visit%3F&dealer_id=5&topic=warranty&limit=2'
```

```json
{"data": [{
  "text": "The only cost is a one-time transfer fee of\n\n$125, paid at the Winnipeg service desk ... Deductible. Each approved repair visit carries a deductible of $250. If several covered parts are repaired during the same visit you pay the deductible once.",
  "score": 0.1818,
  "citation": {"document_id": 1, "document_title": "Maple Motors Certified Used Vehicle Warranty", "dealer_id": 5,
               "topic": "warranty", "chunk_position": 6, "start_offset": 1991, "end_offset": 2341,
               "content_hash": "daaf7d6e5aca27d728fb3a2833d87ba69375b22496c698d70e8908562cf6d9f4"}}],
 "meta": {"mode": "hybrid"}}
```

Parameters: `q` (required, 1 to 200 characters, no NUL byte, valid UTF-8, as for listing search), `limit`, `dealer_id`, `topic` (`warranty`, `trade_in`, `financing`, `service`, `returns`), `mode`. The contract is in `openapi/openapi.yaml`; responses are validated against it in `tests/Feature/Api/SearchKnowledgeTest.php`. The endpoint is rate limited like listing search (`vector.search.rate_limit_per_minute`, 60 a minute per address) with a counter of its own.

An honest example of the other kind: `q=How long is the engine and transmission warranty?` without a filter returned, first, a chunk of a warranty document about keeping receipts that shares the words "long" and "warranty". Twelve dealers have the same template and different figures, so an unfiltered question without a figure or a name has no right dealer, and a lexical retriever has no way to prefer the powertrain paragraph over any other that says "long". A dealer or a topic filter, or the figure in the question, is what the retriever needs.

## Measuring it

```sh
make seed                       # the dealers (seed 1); needed once
make seed-docs                  # 12 dealers, 54 documents (seed 1)
make index-docs                 # chunk and embed
make rag-eval                   # recall, MRR, nDCG, document hit per mode and class
make rag-eval ARGS="--sweep=200:0,400:100,800:100"   # compare chunk sizes and overlaps: a fresh index each
make rag-eval ARGS="--chunk-size=800 --overlap=100"  # evaluate one other chunking (leaves the index cut that way; `make index-docs` restores the configured one)
make rag-eval ARGS="--exact"    # score the vector lists against exact search
```

Other options: `--modes`, `--parser`, `--rrf-k`, `--candidates` (this run only), `--rebuild-index`, `--file`. The golden set `resources/retrieval/knowledge-golden-queries.json` is written for the documents of `make seed-docs` with seed 1 over the dealers of `make seed` with seed 1.

**Golden set.** 44 questions, each with a class and a rule. A rule names a dealer and a topic when it needs them and strings that a chunk must **all** contain (case-insensitive); the relevant chunks are the chunks of those documents that contain them. Classes:

| Class | Questions | What it tests | Example |
|---|---|---|---|
| `fact` | 12 | A question that shares its words with the document, the dealer's figure included, with no filter. | `Which dealer adds a trade-in bonus of $500 for vehicles up to 10 years old?` |
| `paraphrase` | 10 | The same kind of question in other words, scoped to the dealer. It shares no stemmed word with the relevant document, proved by `tests/Feature/Knowledge/GoldenSetFileTest.php` (title and body, `english` configuration; I checked that it fails when a shared word is introduced). | `What supplementary reward is granted for surrendering my previous automobile alongside acquiring a fresher model?` |
| `filtered` | 12 | A generic question, the same text for different dealers, scoped by dealer and topic, by dealer, or by topic (the last with a figure in the question). | `What is the deductible for each approved repair visit?` with `dealer_id` and `topic` |
| `boundary` | 10 | The answer needs both halves of a sentence that a paragraph break cuts in two, so the relevant chunk must hold both (two strings). Dealer and topic filter. | `What is the one-time fee to pass the remaining warranty on to the new owner?` |

**Metrics**: recall@5 (hits over `min(5, relevant)`), MRR@5 and nDCG@5 with binary relevance, from `App\Shared\Retrieval\RetrievalMetrics` (shared with the listing evaluation, ADR 0051), plus:

- **Relevant passages, not chunks.** Relevant chunks of one document that overlap one another hold the same text, so they count as one relevant passage, and a retrieved chunk counts as the passage it belongs to, once. Without this a result that the overlap policy had reduced to one chunk would score half.
- **unanswerable**: no chunk of the index holds the whole answer (the chunking cut it); the question scores 0 on the chunk metrics and is counted here. At a size where every `boundary` fact is whole, this is 0.
- **document hit@5**: a relevant document, whatever chunk of it, is among the five passages. It answers "was the right document retrieved at all" and sits next to the chunk-level recall.
- **chance**: the expected value of each metric for a uniformly random ranking of the chunks that pass the question's filters, computed in closed form (`ChanceBaseline`, tested on hand-worked examples). Questions scoped to a few chunks score well by chance, and a chunk-level metric depends on how many chunks there are: read every number next to this row.
- **empty results**: questions for which the mode returned nothing.

The metrics depend only on the database and the settings; two runs on the same index print the same numbers.

### The chosen configuration: chunks of 400, overlap 100, OR parser, RRF k 10

502 chunks (average 336 characters, 104 to 400), 54 documents, 44 questions, `make rag-eval`:

| mode | question class | questions | empty results | unanswerable | recall@5 | MRR@5 | nDCG@5 | document hit@5 |
| chance | fact | 12 | 0 | 0 | 0.010 | 0.005 | 0.006 | 0.091 |
| chance | paraphrase | 10 | 0 | 0 | 0.118 | 0.054 | 0.070 | 0.728 |
| chance | filtered | 12 | 0 | 0 | 0.221 | 0.117 | 0.134 | 0.826 |
| chance | boundary | 10 | 0 | 2 | 0.467 | 0.213 | 0.276 | 1.000 |
| chance | all | 44 | 0 | 2 | 0.196 | 0.094 | 0.117 | 0.643 |
| fulltext | fact | 12 | 0 | 0 | 1.000 | 0.958 | 0.969 | 1.000 |
| fulltext | paraphrase | 10 | 2 | 0 | 0.000 | 0.000 | 0.000 | 0.000 |
| fulltext | filtered | 12 | 0 | 0 | 0.983 | 1.000 | 0.982 | 1.000 |
| fulltext | boundary | 10 | 0 | 2 | 0.500 | 0.400 | 0.426 | 1.000 |
| fulltext | all | 44 | 2 | 2 | 0.655 | 0.625 | 0.629 | 0.773 |
| vector | fact | 12 | 0 | 0 | 0.917 | 0.590 | 0.671 | 0.917 |
| vector | paraphrase | 10 | 0 | 0 | 0.200 | 0.120 | 0.139 | 0.600 |
| vector | filtered | 12 | 0 | 0 | 0.967 | 0.799 | 0.832 | 1.000 |
| vector | boundary | 10 | 0 | 2 | 0.600 | 0.500 | 0.526 | 1.000 |
| vector | all | 44 | 0 | 2 | 0.695 | 0.520 | 0.561 | 0.886 |
| hybrid | fact | 12 | 0 | 0 | 1.000 | 0.854 | 0.891 | 1.000 |
| hybrid | paraphrase | 10 | 0 | 0 | 0.100 | 0.020 | 0.039 | 0.600 |
| hybrid | filtered | 12 | 0 | 0 | 0.983 | 0.958 | 0.952 | 1.000 |
| hybrid | boundary | 10 | 0 | 2 | 0.700 | 0.600 | 0.626 | 1.000 |
| hybrid | all | 44 | 0 | 2 | 0.723 | 0.635 | 0.654 | 0.909 |

**HNSW builds.** HNSW builds are not deterministic (docs/retrieval-eval.md, "Index build variance"). Here the table above is an index-scan run. Rebuilding the index four times (`--rebuild-index`) printed the same numbers every time, and `--exact` (no index scan, every vector compared) printed the same numbers again: with 502 vectors and `hnsw.ef_search` 40 the index finds what exact search finds. In the sweep below the index-scan run and an `--exact` run were compared on the vector and hybrid rows (four metrics, ten settings, 80 cells) and differed in one cell (800:100 hybrid MRR, 0.523 against 0.521), so that table is the index-scan run; the numbers of the listing evaluation, with 20000 vectors, vary much more (up to 0.16 on a class in three builds).

### Chunk size and overlap

`make rag-eval ARGS="--sweep=200:0,200:50,400:0,400:100,800:0,800:100,800:200,1600:0,1600:200,4000:0"`: every pair cuts and embeds all 54 documents again from scratch (`--all` semantics, nothing reused) and rebuilds the HNSW index, then runs the golden set. OR parser, k 10, index scan. 4000 is larger than any document: one chunk per document. `index s` is the wall time of chunking, embedding and storing (the fake embedder takes almost no time, so it is mostly the per-chunk statements of the indexer; not profiled), a single run each on a laptop under Docker: the first row includes warm-up, and the figures show only that indexing 54 documents takes a second or two at any of these settings.

| chunk size | overlap | chunks | avg chars | index s | mode | unanswerable | recall@5 | MRR@5 | nDCG@5 | document hit@5 |
|---|---|---|---|---|---|---|---|---|---|---|
| 200 | 0 | 1057 | 145 | 1.4 | chance | 6 | 0.069 | 0.034 | 0.041 | 0.635 |
| 200 | 0 | 1057 | 145 | 1.4 | fulltext | 6 | 0.636 | 0.610 | 0.617 | 0.773 |
| 200 | 0 | 1057 | 145 | 1.4 | vector | 6 | 0.577 | 0.478 | 0.501 | 0.932 |
| 200 | 0 | 1057 | 145 | 1.4 | hybrid | 6 | 0.636 | 0.595 | 0.605 | 0.864 |
| 200 | 50 | 1067 | 151 | 1.1 | chance | 4 | 0.080 | 0.039 | 0.048 | 0.635 |
| 200 | 50 | 1067 | 151 | 1.1 | fulltext | 4 | 0.636 | 0.614 | 0.620 | 0.773 |
| 200 | 50 | 1067 | 151 | 1.1 | vector | 4 | 0.655 | 0.501 | 0.539 | 0.932 |
| 200 | 50 | 1067 | 151 | 1.1 | hybrid | 4 | 0.636 | 0.598 | 0.608 | 0.909 |
| 400 | 0 | 470 | 328 | 0.7 | chance | 2 | 0.203 | 0.097 | 0.121 | 0.641 |
| 400 | 0 | 470 | 328 | 0.7 | fulltext | 2 | 0.684 | 0.652 | 0.659 | 0.750 |
| 400 | 0 | 470 | 328 | 0.7 | vector | 2 | 0.645 | 0.461 | 0.499 | 0.864 |
| 400 | 0 | 470 | 328 | 0.7 | hybrid | 2 | 0.689 | 0.569 | 0.595 | 0.818 |
| 400 | 100 | 502 | 336 | 0.8 | chance | 2 | 0.196 | 0.094 | 0.117 | 0.643 |
| 400 | 100 | 502 | 336 | 0.8 | fulltext | 2 | 0.655 | 0.625 | 0.629 | 0.773 |
| 400 | 100 | 502 | 336 | 0.8 | vector | 2 | 0.695 | 0.520 | 0.561 | 0.886 |
| 400 | 100 | 502 | 336 | 0.8 | hybrid | 2 | 0.723 | 0.635 | 0.654 | 0.909 |
| 800 | 0 | 237 | 652 | 1.2 | chance | 1 | 0.389 | 0.196 | 0.240 | 0.649 |
| 800 | 0 | 237 | 652 | 1.2 | fulltext | 1 | 0.741 | 0.686 | 0.693 | 0.773 |
| 800 | 0 | 237 | 652 | 1.2 | vector | 1 | 0.623 | 0.406 | 0.444 | 0.750 |
| 800 | 0 | 237 | 652 | 1.2 | hybrid | 1 | 0.742 | 0.521 | 0.561 | 0.864 |
| 800 | 100 | 243 | 663 | 1.0 | chance | 0 | 0.409 | 0.203 | 0.249 | 0.647 |
| 800 | 100 | 243 | 663 | 1.0 | fulltext | 0 | 0.750 | 0.682 | 0.702 | 0.773 |
| 800 | 100 | 243 | 663 | 1.0 | vector | 0 | 0.609 | 0.430 | 0.464 | 0.795 |
| 800 | 100 | 243 | 663 | 1.0 | hybrid | 0 | 0.740 | 0.523 | 0.569 | 0.864 |
| 800 | 200 | 267 | 699 | 0.9 | chance | 0 | 0.391 | 0.196 | 0.240 | 0.648 |
| 800 | 200 | 267 | 699 | 0.9 | fulltext | 0 | 0.705 | 0.667 | 0.676 | 0.773 |
| 800 | 200 | 267 | 699 | 0.9 | vector | 0 | 0.532 | 0.434 | 0.444 | 0.818 |
| 800 | 200 | 267 | 699 | 0.9 | hybrid | 0 | 0.683 | 0.563 | 0.586 | 0.886 |
| 1600 | 0 | 117 | 1323 | 0.6 | chance | 1 | 0.488 | 0.319 | 0.354 | 0.671 |
| 1600 | 0 | 117 | 1323 | 0.6 | fulltext | 1 | 0.750 | 0.682 | 0.701 | 0.773 |
| 1600 | 0 | 117 | 1323 | 0.6 | vector | 1 | 0.609 | 0.448 | 0.482 | 0.750 |
| 1600 | 0 | 117 | 1323 | 0.6 | hybrid | 1 | 0.767 | 0.572 | 0.616 | 0.841 |
| 1600 | 200 | 127 | 1303 | 0.6 | chance | 0 | 0.492 | 0.317 | 0.354 | 0.666 |
| 1600 | 200 | 127 | 1303 | 0.6 | fulltext | 0 | 0.705 | 0.648 | 0.664 | 0.773 |
| 1600 | 200 | 127 | 1303 | 0.6 | vector | 0 | 0.539 | 0.401 | 0.425 | 0.795 |
| 1600 | 200 | 127 | 1303 | 0.6 | hybrid | 0 | 0.756 | 0.571 | 0.613 | 0.932 |
| 4000 | 0 | 54 | 2867 | 0.7 | chance | 0 | 0.701 | 0.526 | 0.560 | 0.736 |
| 4000 | 0 | 54 | 2867 | 0.7 | fulltext | 0 | 0.773 | 0.773 | 0.770 | 0.773 |
| 4000 | 0 | 54 | 2867 | 0.7 | vector | 0 | 0.781 | 0.606 | 0.643 | 0.818 |
| 4000 | 0 | 54 | 2867 | 0.7 | hybrid | 0 | 0.983 | 0.749 | 0.797 | 1.000 |

recall@5 by question class:

| chunk size | overlap | mode | fact | paraphrase | filtered | boundary |
|---|---|---|---|---|---|---|
| 200 | 0 | chance | 0.005 | 0.056 | 0.103 | 0.119 |
| 200 | 0 | fulltext | 1.000 | 0.000 | 1.000 | 0.400 |
| 200 | 0 | vector | 0.917 | 0.100 | 0.783 | 0.400 |
| 200 | 0 | hybrid | 1.000 | 0.000 | 1.000 | 0.400 |
| 200 | 50 | chance | 0.005 | 0.056 | 0.103 | 0.166 |
| 200 | 50 | fulltext | 1.000 | 0.000 | 1.000 | 0.400 |
| 200 | 50 | vector | 1.000 | 0.100 | 0.983 | 0.400 |
| 200 | 50 | hybrid | 1.000 | 0.000 | 1.000 | 0.400 |
| 400 | 0 | chance | 0.011 | 0.127 | 0.233 | 0.474 |
| 400 | 0 | fulltext | 0.917 | 0.000 | 0.925 | 0.800 |
| 400 | 0 | vector | 0.750 | 0.200 | 0.783 | 0.800 |
| 400 | 0 | hybrid | 0.917 | 0.000 | 0.942 | 0.800 |
| 400 | 100 | chance | 0.010 | 0.118 | 0.221 | 0.467 |
| 400 | 100 | fulltext | 1.000 | 0.000 | 0.983 | 0.500 |
| 400 | 100 | vector | 0.917 | 0.200 | 0.967 | 0.600 |
| 400 | 100 | hybrid | 1.000 | 0.100 | 0.983 | 0.700 |
| 800 | 0 | chance | 0.021 | 0.247 | 0.447 | 0.900 |
| 800 | 0 | fulltext | 1.000 | 0.000 | 0.967 | 0.900 |
| 800 | 0 | vector | 0.333 | 0.600 | 0.700 | 0.900 |
| 800 | 0 | hybrid | 0.833 | 0.300 | 0.888 | 0.900 |
| 800 | 100 | chance | 0.021 | 0.242 | 0.445 | 1.000 |
| 800 | 100 | fulltext | 1.000 | 0.000 | 1.000 | 0.900 |
| 800 | 100 | vector | 0.500 | 0.500 | 0.733 | 0.700 |
| 800 | 100 | hybrid | 0.917 | 0.300 | 0.879 | 0.800 |
| 800 | 200 | chance | 0.019 | 0.223 | 0.409 | 0.983 |
| 800 | 200 | fulltext | 1.000 | 0.000 | 1.000 | 0.700 |
| 800 | 200 | vector | 0.500 | 0.300 | 0.700 | 0.600 |
| 800 | 200 | hybrid | 0.917 | 0.200 | 0.921 | 0.600 |
| 1600 | 0 | chance | 0.043 | 0.509 | 0.571 | 0.900 |
| 1600 | 0 | fulltext | 1.000 | 0.000 | 1.000 | 0.900 |
| 1600 | 0 | vector | 0.333 | 0.600 | 0.650 | 0.900 |
| 1600 | 0 | hybrid | 0.833 | 0.400 | 0.896 | 0.900 |
| 1600 | 200 | chance | 0.039 | 0.463 | 0.545 | 1.000 |
| 1600 | 200 | fulltext | 1.000 | 0.000 | 1.000 | 0.700 |
| 1600 | 200 | vector | 0.250 | 0.600 | 0.475 | 0.900 |
| 1600 | 200 | hybrid | 0.667 | 0.600 | 0.854 | 0.900 |
| 4000 | 0 | chance | 0.093 | 1.000 | 0.812 | 1.000 |
| 4000 | 0 | fulltext | 1.000 | 0.000 | 1.000 | 1.000 |
| 4000 | 0 | vector | 0.333 | 1.000 | 0.862 | 1.000 |
| 4000 | 0 | hybrid | 1.000 | 1.000 | 0.938 | 1.000 |

Reading, with the caveat that a class has 10 to 12 questions (one question is 0.08 to 0.10 of recall) and that the choice was made on the same questions:

- **Chunk-level recall is not comparable across sizes.** A smaller chunk means more chunks to choose from: the `chance` rows climb from 0.07 (200) to 0.20 (400), 0.41 (800), 0.49 (1600) and 0.70 (one chunk per document). A whole-document chunk reaches the highest raw numbers (hybrid recall 0.983, document hit 1.000) because five passages of five chunks per dealer are nearly the whole pool; it also delivers about 2900 characters per passage. The `paraphrase` class at 4000 scores 1.000 for chance, vector and hybrid, for the same reason (full-text, which finds nothing there, scores 0.000).
- **Among the sizes up to 1600, 400 with an overlap of 100 has the best hybrid MRR (0.635) and nDCG (0.654)** and a document hit of 0.909, with passages of about 340 characters. Against 800 with 100 (MRR 0.523, nDCG 0.569, recall 0.740) its recall is 0.017 lower and its MRR 0.112 higher. The ranking of 400:100 first held with RRF k 60 (MRR 0.634) and with the AND parser (0.559 against 0.456 for 800:100). It is a preference with a margin of a few questions, not a proof; 800 and 1600 stay defensible if answers need more context per passage.
- **A larger chunk does not help where the answer is a short fact.** `fact` and `filtered` questions are answered by full-text at a recall of 0.92 to 1.0 from 200 characters up; larger chunks only lower the overall MRR of hybrid (0.635 at 400:100 against 0.523 at 800:100 and 0.521 at 800:0), probably because the vector list, which is poor on long chunks of mixed text, has more to say there (a hypothesis; per-class MRR was not tabulated for the sweep). **Larger chunks do help answerability**: unanswerable `boundary` questions fall from 6 (200:0) and 4 (200:50) to 2 (400) and 0 (800 with an overlap, 1600 with an overlap).
- **Overlap.** At 400, an overlap of 100 against none raised hybrid recall by 0.034, MRR by 0.066 and the document hit by 0.091; at 800 it changed nothing (0.740 against 0.742) and 200 lowered full-text recall to 0.705; at 1600 it was mixed. Overlap costs chunks (502 against 470 at 400, 243 against 237 at 800) and, at the same time, is cut away again by the de-duplication of results (ADR 0050). In the `boundary` class overlap did not help consistently: hybrid recall 0.8 (400:0), 0.7 (400:100), 0.9 (800:0), 0.8 (800:100), 0.6 (800:200). Hypothesis, not tested: a blank line is a hard sentence boundary and the overlap repeats at most 100 characters of whole sentences, so it rejoins the two halves of the cut sentence only when both halves are short.
- **Hybrid does not beat full-text where the words are shared.** With the OR parser, full-text alone has MRR 0.958 on `fact` and 1.000 on `filtered` at 400:100; hybrid has 0.854 and 0.958, because the vector list on this embedder adds ranks that are partly noise. Hybrid wins overall on recall (0.723 against 0.655) through `boundary` (0.7 against 0.5, two questions) and `paraphrase` (0.1 against 0.0, one question).

### Parser, RRF constant and depth

At 400:100, full-text and hybrid (index scan):

| parser | mode | question class | empty results | recall@5 | MRR@5 | nDCG@5 | document hit@5 |
|---|---|---|---|---|---|---|---|
| `websearch` | fulltext | fact | 7 | 0.417 | 0.417 | 0.417 | 0.417 |
| `websearch` | fulltext | filtered | 9 | 0.250 | 0.250 | 0.250 | 0.250 |
| `websearch` | fulltext | boundary | 8 | 0.100 | 0.100 | 0.100 | 0.200 |
| `websearch` | fulltext | all | 34 | 0.205 | 0.205 | 0.205 | 0.227 |
| `websearch` | hybrid | fact | 0 | 1.000 | 0.736 | 0.802 | 1.000 |
| `websearch` | hybrid | filtered | 0 | 0.967 | 0.799 | 0.832 | 1.000 |
| `websearch` | hybrid | boundary | 0 | 0.600 | 0.500 | 0.526 | 1.000 |
| `websearch` | hybrid | all | 0 | 0.718 | 0.559 | 0.597 | 0.909 |
| `or` | fulltext | fact | 0 | 1.000 | 0.958 | 0.969 | 1.000 |
| `or` | fulltext | filtered | 0 | 0.983 | 1.000 | 0.982 | 1.000 |
| `or` | fulltext | boundary | 0 | 0.500 | 0.400 | 0.426 | 1.000 |
| `or` | fulltext | all | 2 | 0.655 | 0.625 | 0.629 | 0.773 |
| `or` | hybrid | fact | 0 | 1.000 | 0.854 | 0.891 | 1.000 |
| `or` | hybrid | filtered | 0 | 0.983 | 0.958 | 0.952 | 1.000 |
| `or` | hybrid | boundary | 0 | 0.700 | 0.600 | 0.626 | 1.000 |
| `or` | hybrid | all | 0 | 0.723 | 0.635 | 0.654 | 0.909 |

The AND parser of listing search leaves 34 of 44 questions without a full-text match: a sentence has too many words for all of them to occur in one chunk. The OR parser is why full-text retrieval works here at all (recall 0.655 against 0.205), and it is also better in hybrid mode (MRR 0.635 against 0.559). The `fact` rows of `websearch` full-text are the questions whose words all happened to be in one chunk.

RRF constant, hybrid, OR parser, 400:100:

| k | recall@5 | MRR@5 | nDCG@5 | document hit@5 |
|---|---|---|---|---|
| 1 | 0.723 | 0.644 | 0.659 | 0.909 |
| 5 | 0.723 | 0.636 | 0.653 | 0.909 |
| 10 | 0.723 | 0.635 | 0.654 | 0.909 |
| 20 | 0.723 | 0.634 | 0.653 | 0.886 |
| 60 | 0.723 | 0.634 | 0.653 | 0.886 |

At 400:100 the constant does not matter (recall is identical, MRR within 0.010). It did at 800:100, which is where it was chosen: k 60 scored hybrid recall 0.626 and k 1 to 10 scored 0.740 to 0.774, because the large constant let ranks of the noisy vector list outweigh full-text hits on unfiltered questions in a pool of 243 big chunks. The default is 10; with the chunking that was finally chosen nothing in these numbers prefers it to 60.

Candidates per list, hybrid, k 10:

| candidates | recall@5 | MRR@5 | nDCG@5 | document hit@5 |
|---|---|---|---|---|
| 5 | 0.723 | 0.636 | 0.656 | 0.909 |
| 10 | 0.700 | 0.631 | 0.645 | 0.886 |
| 20 | 0.723 | 0.635 | 0.654 | 0.909 |
| 50 | 0.723 | 0.635 | 0.654 | 0.909 |

Nothing above 20 changes anything on 502 chunks, which is smaller than the lists; the default of 50 is far above what this corpus can use.

## What the numbers show and do not show

**They show**, for this corpus, this embedder and these rules:

- A lexical embedder plus full-text finds the right passage when the question shares words with it (the `fact` and `filtered` classes: recall 0.98 to 1.0 for full-text and hybrid, against a chance of 0.01 and 0.22). The document is found even more often than the passage (document hit 1.000 on both classes).
- Retrieval that cuts a fact in half cannot be repaired by ranking: 2 of the 10 `boundary` questions have no chunk with the whole answer at 400:100, and over all 10 the recall is 0.5 (full-text) to 0.7 (hybrid).
- **Nothing here answers a paraphrase.** `paraphrase`: full-text returns nothing for 2 questions and the wrong chunk for the others (recall 0.000, by construction: no shared word), vector 0.200 recall and 0.600 document hit, hybrid 0.100 and 0.600. A random ranking scores 0.118 recall and 0.728 document hit: the vector list is about at chance on chunks and **below** it on documents. The hashing embedder shares only words, so a paraphrase with no shared word gives it only the stop words and hash collisions to work with. That is the gap a semantic embedder has to close.

**They do not show**:

- Anything about real queries, real documents or real embeddings. The questions are written by the author of the seeder, in two cases to share no word with the text; the documents are templates; the rule that defines relevance is a substring.
- Quality differences smaller than a few questions. A class has 10 to 12 questions, the whole set 44; a difference of one question is 0.08 to 0.10 in a class and 0.023 overall. The chunking, the parser and the RRF constant were chosen on the questions they are reported on, with no held-out set, so the chosen configuration is probably a little better here than it would be elsewhere.
- That larger chunks are worse in general. They score lower MRR here, with a fake embedder whose vectors of long chunks are dominated by common words (hypothesis, not tested with another embedder); with a semantic embedder the balance may differ.
- Latency, memory or index behaviour at scale. The corpus has 502 chunks; HNSW and exact search agree on it, and nothing about 20000 or 2 million chunks follows.
- What to do when no document answers. There is no similarity threshold and no measurement of one.
- Anything about the generation step.

## Reading the code

| What | Where |
|---|---|
| Chunking | `app/Modules/Knowledge/Chunking/Chunker.php`, `Chunk.php` |
| Indexing | `app/Modules/Knowledge/Indexing/DocumentIndexer.php`, `IndexResult.php`, `Console/IndexDocumentsCommand.php` |
| Seeding | `app/Modules/Knowledge/Seeding/` (`DocumentGenerator`, `PolicyTexts`, `DocumentSeeder`), `Console/SeedDocumentsCommand.php` |
| Retrieval | `app/Modules/Knowledge/Retrieval/Retriever.php`, `Passage.php`, `Citation.php`; `app/Shared/Search/PostgresRankedSearch.php` |
| Endpoint | `app/Modules/Knowledge/Http/`, `routes/api.php`, `openapi/openapi.yaml` |
| Evaluation | `app/Modules/Knowledge/Retrieval/` (`GoldenSet`, `RelevantPassages`, `RetrievalEvaluation`, `ChanceBaseline`), `Console/RetrievalEvalCommand.php`, `resources/retrieval/knowledge-golden-queries.json` |
| Configuration | `config/knowledge.php`, `config/vector.php` (collection `document_chunks`) |
