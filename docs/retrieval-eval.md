# Retrieval evaluation

How well do the three search modes of `GET /api/v1/listings/search` (`fulltext`, `vector`, `hybrid`) find the right listings, and which parameters were chosen from that. Decisions: ADR 0045 (hybrid search), 0046 (tsvector), 0047 (this evaluation). Vector search itself: [vector-search.md](vector-search.md).

**Read the numbers with three limits in mind.** The embedder is the fake one (`FakeEmbedder`: feature hashing of words), so "vector" closeness is lexical, not semantic. The relevance labels are rules over the synthetic data of `make seed`, written by the author of the search, using phrases the seeder is known to emit; they are not human judgements. The data is 20000 synthetic listings generated from templates (a few dozen sentences), which is far more repetitive than real listings. The tables compare configurations on this data. They do not predict quality on real queries, and they do not measure semantic search at all.

Two more things to know before reading a table. First, for the `keyword` class and for several `filtered` queries the relevance rule is the query's own words (the model is `RAV4` and the query is `RAV4`), so full-text search scoring 1.000 there is an artefact of how the labels were written, not a finding. The comparison of hybrid with full-text therefore rests mainly on the 13 `attribute_feature` queries, where the rule is not just the query. Second, the numbers of the vector and hybrid modes depend on which HNSW index build is in the database (builds are not deterministic): see "Index build variance" below. The full-text numbers do not.

## Golden set

`resources/retrieval/golden-queries.json`, 47 queries, loaded by `App\Modules\Listings\Retrieval\GoldenSet` (it rejects a malformed entry with a message naming the query). One entry:

```json
{
  "id": "af-suv-heated-camera",
  "class": "attribute_feature",
  "query": "SUV with heated seats and a backup camera",
  "filters": {},
  "relevant": [
    {"column": "body_type", "in": ["suv"]},
    {"description_contains": "heated seats"},
    {"description_contains": "a backup camera"}
  ]
}
```

- `filters` (optional) are request filters (`make`, `model`, `body_type`, `transmission`, `fuel_type`, `dealer_id`): they are passed to the search and a relevant listing must pass them too.
- `relevant` is a list of conditions that all must hold. A listing is relevant when it is active, passes the filters and satisfies every condition. Shapes: `{"column": c, "in": [...]}` for `make`, `model`, `body_type`, `transmission`, `fuel_type`; `{"column": "year", "gte": n, "lte": n}`; `{"title_contains": s}`; `{"description_contains": s}`; `{"description_contains_any": [s, ...]}` (substrings, case-insensitive). The conditions are evaluated by PostgreSQL when the evaluation runs (`RelevantListings`), so the set follows the data; if a query has no relevant listing the command stops with an error naming it.
- Relevance is binary.

Classes:

| Class | Queries | What it tests | Example |
|---|---|---|---|
| `keyword` | 13 | Make, model and trim words. Relevant: the make or model (and trim in the title). | `Wrangler Sport` |
| `attribute_feature` | 13 | Attributes and features in natural wording that shares vocabulary with the descriptions. Relevant: the attribute value plus the feature phrase. | `hybrid sedan with adaptive cruise control` |
| `paraphrase` | 11 | Wording that shares no stemmed word with the relevant listings (proved by a test). Relevant: the meaning, as a rule on the attribute or on the phrase the seeder writes. | `warms your hands in January` (relevant: "heated steering wheel") |
| `filtered` | 10 | A short text query with one equality filter. | `winter roads` with `make=Subaru` |

Relevant listings per query (min / median / max): keyword 21 / 242 / 1789, attribute_feature 5 / 43 / 108, paraphrase 264 / 1285 / 2235, filtered 23 / 164 / 917, out of 17929 active listings. The paraphrase rules are loose on purpose (a body type or a fuel type), so a ranking with no information would already hit about 7 % of the time (the median 1285 of 17929); read paraphrase recall against that.

The paraphrase queries must share no vocabulary with the listings their rule calls relevant. A test proves it (`tests/Feature/Listings/GoldenParaphraseVocabularyTest.php`): it seeds the 20000 listings, stems every paraphrase query with the text search configuration of the search (stop words drop out), and fails if any resulting word occurs in the title, make, model or description of any relevant listing. It found six of the eleven queries flagged on first run (`power`, `two`, `wheel`, `light`, `steer`/`back`, `good`), which were reworded; a second round caught `caravan` (a model name) and `suit`. `pp-thrifty` was narrowed to hybrid powertrains only (it had included plug-in hybrids, which is debatable). The test covers the full-text vocabulary only: the fake embedder also hashes stop words ("a", "the", "for", "on"), which both sides share.

## Metrics

For every query and mode the top 10 are compared with the relevant set:

- **recall@10** = hits in the top 10 / `min(10, number of relevant)`. The denominator is capped: a query with 300 relevant listings cannot return them all in ten places, so ten relevant results score 1.
- **MRR@10**: mean over queries of 1 / rank of the first relevant listing in the top 10 (0 if none).
- **nDCG@10**: binary gains, discount `1 / log2(rank + 1)`, normalised by the ideal ranking of `min(10, relevant)` hits.
- **empty results**: queries for which the mode returned nothing.
- **median ms**: wall time of `ListingSearch::search` (embedding the query, SQL, loading the listings and dealers) seen from PHP in the `app` container, after one untimed call per query. It varies between runs; the metrics do not.

The functions are `App\Modules\Listings\Retrieval\RetrievalMetrics`, tested on hand-computed examples (`tests/Unit/Listings/RetrievalMetricsTest.php`).

## Running it

```sh
make retrieval-eval                                   # three modes, with latency
make retrieval-eval ARGS="--no-latency"               # metrics only: identical on every run for the same database
make retrieval-eval ARGS="--modes=hybrid --parser=or --rrf-k=20 --candidates=50"   # one run with other settings
make retrieval-eval ARGS="--file=path/to/other.json"
```

`--parser`, `--rrf-k` and `--candidates` override `search.fulltext.parser`, `search.hybrid.rrf_k` and `search.hybrid.candidates` for one run. The stack must be up, with `make seed` (seed 1, 20000 listings) and `make embed ARGS="--sync"` done: the rules assume that data. Two consecutive `--no-latency` runs on the same database printed identical output (checked by `diff`); a rebuilt HNSW index changes the vector and hybrid numbers (see below).

## Index build variance

HNSW builds are not deterministic, and the vector list of the vector and hybrid modes runs on the index. With the same queries, the same settings and the same data, three builds gave:

| build | vector keyword recall | vector attribute_feature recall | vector all (recall / nDCG) | hybrid all (recall / nDCG) |
|---|---|---|---|---|
| B | 0.831 | 0.577 | 0.566 / 0.579 | 0.709 / 0.709 |
| C (used for the tables below) | 0.915 | 0.523 | 0.579 / 0.588 | 0.706 / 0.704 |

An earlier build (A), measured with six different paraphrase wordings, gave vector keyword 0.754 and vector all 0.543, hybrid all 0.700. Build A, B and C differ by up to 0.16 on a class of the vector mode, and by about 0.01 on the overall hybrid recall. Full-text numbers never moved. Every difference below that is smaller than the noise from the index build, on top of the sampling noise of 47 queries. Builds B and C came from the same migration and a `REINDEX`; nothing else changed between them. All the tables in this document except this one come from build C.

## Choosing the full-text parser

Full-text and hybrid mode, `all` rows, at the current candidate depth N = 100 (and N = 50 for comparison), k = 60:

| parser | N | mode | empty results | recall@10 | MRR@10 | nDCG@10 |
|---|---|---|---|---|---|---|
| `websearch` | 100 | fulltext | 12 | 0.706 | 0.723 | 0.709 |
| `or` | 100 | fulltext | 10 | 0.698 | 0.723 | 0.704 |
| `websearch` | 100 | hybrid | 0 | 0.706 | 0.719 | 0.704 |
| `or` | 100 | hybrid | 0 | 0.683 | 0.719 | 0.686 |
| `websearch` | 50 | hybrid | 0 | 0.691 | 0.719 | 0.694 |
| `or` | 50 | hybrid | 0 | 0.672 | 0.719 | 0.678 |

At N = 100 the difference in hybrid is 0.023 recall and 0.018 nDCG, about one query out of 47, which is what 47 queries can resolve; in full-text mode it is 0.008 and 0.005. The evidence does not separate the parsers. `websearch` is the default as a convention (AND semantics, the syntax of a web search box: quotes, `or`, a minus sign), backed by weak evidence that it is not worse. AND semantics returns nothing for 12 of 47 queries in full-text mode (the 11 paraphrases and one filtered query); OR-ing the terms returns something for 2 of those and bought no recall. A third parser, `plain` (`plainto_tsquery`), gave results identical to `websearch` on every query in the first round of measurement (no golden query uses web syntax), so it was dropped as an option without a use. `or` stays in the code only as an alternative for this evaluation.

## Choosing RRF `k`

Hybrid, `websearch`, N = 100, `all` rows:

| k | recall@10 | MRR@10 | nDCG@10 |
|---|---|---|---|
| 1 | 0.668 | 0.697 | 0.666 |
| 10 | 0.683 | 0.719 | 0.685 |
| 30 | 0.704 | 0.719 | 0.703 |
| 60 | 0.706 | 0.719 | 0.704 |
| 200 | 0.706 | 0.719 | 0.704 |

Small `k` (1, 10) is worse, because rank 1 dominates; from 30 to 200 the numbers are the same within 0.002. `k = 60` is the value of the original RRF paper and the best or tied here; the data does not distinguish it from 30 or 200.

## Choosing the candidate depth N

Hybrid, `websearch`, k = 60, `all` rows:

| N | recall@10 | MRR@10 | nDCG@10 |
|---|---|---|---|
| 10 | 0.657 | 0.716 | 0.663 |
| 20 | 0.666 | 0.716 | 0.673 |
| 50 | 0.691 | 0.719 | 0.694 |
| 100 | 0.706 | 0.719 | 0.704 |
| 200 | 0.709 | 0.729 | 0.708 |

Recall rises with N and flattens after 100. The step from 50 to 100 is small: 0.015 recall and 0.010 nDCG, less than one query out of 47. The default is N = 100 on the trend (every step up to 100 helps, the next one barely does), not on the size of one step; the first assumption of 50 would also be defensible. What the step costs, measured as hybrid median latency over three runs per depth:

| N | all 47 queries | `filtered` class (10 queries, selective filters) |
|---|---|---|
| 50 | 1.71 to 1.73 ms | 6.6 to 7.6 ms |
| 100 | 2.07 to 2.11 ms | 10.5 to 11.3 ms |

So the overall cost is about 0.36 ms, but with a filter it is about 4 ms (the filtered HNSW scan has to look further, ADR 0044). Depths other than 50 and 100 were not timed.

The sweeps were done one after the other (parser, `k`, N), not as a grid; each was run on the same index build.

## Results with the chosen settings

`websearch`, k = 60, N = 100, `hnsw.ef_search` 40, iterative scan `relaxed_order`; 47 queries; 17929 active listings, 20000 embedded; index build C; Docker Desktop on macOS, one client, one run (2026-11-27). The latency column is that run's; the other columns repeat exactly on this database.

| mode | query class | queries | empty results | recall@10 | MRR@10 | nDCG@10 | median ms |
|---|---|---|---|---|---|---|---|
| fulltext | keyword | 13 | 0 | 1.000 | 1.000 | 1.000 | 0.80 |
| fulltext | attribute_feature | 13 | 0 | 0.862 | 0.923 | 0.870 | 0.82 |
| fulltext | paraphrase | 11 | 11 | 0.000 | 0.000 | 0.000 | 0.08 |
| fulltext | filtered | 10 | 1 | 0.900 | 0.900 | 0.900 | 1.32 |
| fulltext | all | 47 | 12 | 0.706 | 0.723 | 0.709 | 0.79 |
| vector | keyword | 13 | 0 | 0.915 | 1.000 | 0.929 | 1.06 |
| vector | attribute_feature | 13 | 0 | 0.523 | 0.737 | 0.552 | 1.25 |
| vector | paraphrase | 11 | 0 | 0.036 | 0.059 | 0.028 | 1.13 |
| vector | filtered | 10 | 0 | 0.810 | 0.817 | 0.809 | 2.60 |
| vector | all | 47 | 0 | 0.579 | 0.668 | 0.588 | 1.20 |
| hybrid | keyword | 13 | 0 | 0.992 | 1.000 | 0.995 | 1.84 |
| hybrid | attribute_feature | 13 | 0 | 0.831 | 0.846 | 0.830 | 2.14 |
| hybrid | paraphrase | 11 | 0 | 0.036 | 0.059 | 0.028 | 1.97 |
| hybrid | filtered | 10 | 0 | 0.910 | 0.912 | 0.907 | 12.52 |
| hybrid | all | 47 | 0 | 0.706 | 0.719 | 0.704 | 2.11 |

## Reading the numbers

What they show:

- Hybrid is better than vector alone on this data: recall@10 0.706 against 0.579 and nDCG 0.704 against 0.588 overall, and better in every class except paraphrase, where they are equal. The overall gap (0.13) is larger than the index build variance (about 0.01 overall), though per class the variance is large.
- **Hybrid does not beat full-text on this data.** Overall they tie: recall 0.706 against 0.706, MRR 0.719 against 0.723, nDCG 0.704 against 0.709. On the `attribute_feature` class, the only one where the labels are not the query's own words, full-text is better: recall 0.862 against 0.831, MRR 0.923 against 0.846. On `keyword` full-text is 1.000 by construction (see the caveat above), hybrid 0.992. On `filtered` hybrid is slightly ahead (0.910 against 0.900), because full-text returned nothing for one query. A likely reason for the attribute result, a hypothesis that was not tested: the vector list puts listings that merely look similar to the hashing embedder among the exact matches, and RRF gives them a place.
- What hybrid does buy is robustness: it returned something for every query (0 empty results against 12 for full-text with AND semantics). Whether that makes it the better default depends on queries this set does not contain.
- The paraphrase class fails for every mode (recall 0.000 to 0.036, against about 0.07 for a ranking with no information, taking the median relevant set of 1285 of 17929). That is the intended result for a lexical embedder: the queries share no stemmed word with the relevant listings, so neither branch can connect them. The vector branch scoring below the no-information level is not explained; a hypothesis, not tested, is that the stop words of the query pull it towards listings with the same function words. These 11 queries are what a semantic embedder has to improve on.
- Hybrid is about twice as slow as vector overall and about five times as slow on the filtered class (12.5 ms against 2.6 ms): the filtered HNSW scan with iterative scan is the cost described in ADR 0044, now paid by the vector list, with N = 100 candidates.

What they do not show:

- Nothing about real users, real queries or real listings. 47 queries written by the author of the search, over templated descriptions, with relevance rules built from the same templates.
- Nothing about semantic search: the vector branch is a bag-of-words hash with 256 dimensions and collisions. "Vector search beats or loses to full-text" cannot be concluded from here.
- No statistical significance. One query is worth 0.02 of a mean over all 47, and 0.08 to 0.1 of a class mean. Differences below about 0.02 overall are not distinguishable; the parser, `k` and N choices rest on that and on convention, except the clear effects (small `k` is worse, shallow candidate lists are worse). On top of that comes the HNSW build variance above.
- The attribute columns (body type, transmission, fuel type) are not in the `tsvector`, so a full-text query can only find them through the words the description happens to contain; this is a design choice, not a measurement.
- Latency is one machine, one client, after a warm-up call.

## Re-running on another embedder

Change `EMBEDDING_PROVIDER`, re-embed (`make embed ARGS="--sync --all"`), and run `make retrieval-eval`: the golden set does not depend on the embedder. Replace the tables above and the defaults with new measurements; the paraphrase class is where a difference is expected. Run it on two index builds if the vector numbers are to be trusted.
