# Retrieval evaluation

How well do the three search modes of `GET /api/v1/listings/search` (`fulltext`, `vector`, `hybrid`) find the right listings, and which parameters were chosen from that. Decisions: ADR 0045 (hybrid search), 0046 (tsvector), 0047 (this evaluation). Vector search itself: [vector-search.md](vector-search.md).

**Read the numbers with three limits in mind.** The embedder is the fake one (`FakeEmbedder`: feature hashing of words), so "vector" closeness is lexical, not semantic. The relevance labels are rules over the synthetic data of `make seed`, written by the author of the search, using phrases the seeder is known to emit; they are not human judgements. The data is 20000 synthetic listings generated from templates (a few dozen sentences), which is far more repetitive than real listings. The tables compare configurations on this data. They do not predict quality on real queries, and they do not measure semantic search at all.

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
| `paraphrase` | 11 | Wording chosen *not* to share words with the relevant descriptions. Relevant: the meaning, as a rule on the attribute or on the phrase the seeder writes. | `warms your hands in January` (relevant: "heated steering wheel") |
| `filtered` | 10 | A short text query with one equality filter. | `winter roads` with `make=Subaru` |

Relevant listings per query (min / median / max): keyword 21 / 242 / 1789, attribute_feature 5 / 43 / 108, paraphrase 264 / 1285 / 3691, filtered 23 / 164 / 917, out of 17929 active listings. The paraphrase rules are loose on purpose (a body type or a fuel type), so a ranking with no information would already hit about 7 % of the time (the median 1285 of 17929); read paraphrase recall against that.

The paraphrase queries are meant to share no content words with the relevant descriptions. That was checked by eye while writing them and indirectly by the results (below), not by a script; the stop words ("a", "the", "for", "on") are shared and the hashing embedder counts them.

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

`--parser`, `--rrf-k` and `--candidates` override `search.fulltext.parser`, `search.hybrid.rrf_k` and `search.hybrid.candidates` for one run. The stack must be up, with `make seed` (seed 1, 20000 listings) and `make embed ARGS="--sync"` done: the rules assume that data. Two consecutive `--no-latency` runs printed identical output (checked by `diff`).

## Choosing the full-text parser

Measured in full-text mode and in hybrid mode (k = 60, N = 50, the settings at that point of the work), 47 queries, `all` rows:

| parser | mode | empty results | recall@10 | MRR@10 | nDCG@10 |
|---|---|---|---|---|---|
| `websearch` | fulltext | 12 | 0.706 | 0.723 | 0.709 |
| `plain` | fulltext | 12 | 0.706 | 0.723 | 0.709 |
| `or` | fulltext | 5 | 0.702 | 0.730 | 0.707 |
| `websearch` | hybrid | 0 | 0.672 | 0.725 | 0.674 |
| `plain` | hybrid | 0 | 0.672 | 0.725 | 0.674 |
| `or` | hybrid | 0 | 0.649 | 0.713 | 0.658 |

`websearch` and `plain` gave identical results on every query (no golden query uses quotes, `or` or a minus sign). AND semantics returned nothing for 12 of 47 queries (all 11 paraphrases and one filtered query), as expected; OR-ing the terms returned something for 7 more of them, but that bought no recall in full-text mode: the totals are within 0.004 of each other, and OR is worse on `attribute_feature` (recall 0.785 against 0.862) and better on `filtered` (0.960 against 0.900). In hybrid mode, where the vector list fills in for an empty full-text list, AND is better (recall 0.672 against 0.649, nDCG 0.674 against 0.658). The default is `websearch`: it ties or wins everywhere that matters for the default mode, and unlike `plain` it lets a client use quotes and a minus sign. The difference between `websearch` and `or` in full-text mode alone is within what 47 queries can show; it is not a finding.

## Choosing RRF `k`

Hybrid, `websearch`, `all` rows:

| k | N = 50: recall | MRR | nDCG | N = 100: recall | MRR | nDCG |
|---|---|---|---|---|---|---|
| 1 | 0.653 | 0.708 | 0.653 | 0.653 | 0.708 | 0.653 |
| 10 | 0.664 | 0.725 | 0.667 | 0.668 | 0.725 | 0.671 |
| 30 | 0.672 | 0.725 | 0.675 | 0.696 | 0.725 | 0.696 |
| 60 | 0.672 | 0.725 | 0.674 | 0.700 | 0.725 | 0.698 |
| 200 | 0.670 | 0.725 | 0.673 | 0.698 | 0.725 | 0.697 |

Small `k` (1, 10) is worse because rank 1 dominates; from 30 to 200 the differences are within 0.004 and 47 queries cannot separate them. `k = 60` is the value of the original RRF paper, it is the best or tied at both depths, and it stays.

## Choosing the candidate depth N

Hybrid, `websearch`, k = 60:

| N | recall@10 | MRR@10 | nDCG@10 |
|---|---|---|---|
| 10 | 0.643 | 0.712 | 0.648 |
| 20 | 0.649 | 0.723 | 0.657 |
| 50 | 0.672 | 0.725 | 0.674 |
| 100 | 0.700 | 0.725 | 0.698 |
| 200 | 0.706 | 0.725 | 0.705 |

Deeper lists help recall: a listing that is moderately ranked by both branches needs both to put it into the candidate list before fusion can lift it. The gain flattens after 100. Median latency of the hybrid mode over all 47 queries: 1.98 ms at N = 50, 2.25 ms at N = 100 (one run each; the other depths were not timed). The default is **N = 100**, not the 50 first assumed. A larger N costs more on filtered queries, where the HNSW scan has to look further (ADR 0044); that was not measured per N.

The three sweeps were done one after the other (parser, then `k` and N), not as a grid, and `k` was re-checked at N = 100 only.

## Results with the chosen settings

`websearch`, k = 60, N = 100, `hnsw.ef_search` 40, iterative scan `relaxed_order`; 47 queries; 17929 active listings, 20000 embedded; Docker Desktop on macOS, one client, one run (2026-11-27). The latency column is that run's; the other columns repeat exactly.

| mode | query class | queries | empty results | recall@10 | MRR@10 | nDCG@10 | median ms |
|---|---|---|---|---|---|---|---|
| fulltext | keyword | 13 | 0 | 1.000 | 1.000 | 1.000 | 0.78 |
| fulltext | attribute_feature | 13 | 0 | 0.862 | 0.923 | 0.870 | 0.83 |
| fulltext | paraphrase | 11 | 11 | 0.000 | 0.000 | 0.000 | 0.08 |
| fulltext | filtered | 10 | 1 | 0.900 | 0.900 | 0.900 | 1.46 |
| fulltext | all | 47 | 12 | 0.706 | 0.723 | 0.709 | 0.78 |
| vector | keyword | 13 | 0 | 0.754 | 0.846 | 0.770 | 1.11 |
| vector | attribute_feature | 13 | 0 | 0.577 | 0.756 | 0.598 | 1.15 |
| vector | paraphrase | 11 | 0 | 0.027 | 0.040 | 0.020 | 1.09 |
| vector | filtered | 10 | 0 | 0.790 | 0.817 | 0.795 | 2.71 |
| vector | all | 47 | 0 | 0.543 | 0.626 | 0.552 | 1.18 |
| hybrid | keyword | 13 | 0 | 0.954 | 1.000 | 0.960 | 1.72 |
| hybrid | attribute_feature | 13 | 0 | 0.854 | 0.887 | 0.850 | 2.23 |
| hybrid | paraphrase | 11 | 0 | 0.027 | 0.040 | 0.020 | 1.96 |
| hybrid | filtered | 10 | 0 | 0.910 | 0.912 | 0.907 | 11.71 |
| hybrid | all | 47 | 0 | 0.700 | 0.725 | 0.698 | 2.18 |

## Reading the numbers

What they show:

- Hybrid is clearly better than vector alone on this data: recall@10 0.700 against 0.543, nDCG 0.698 against 0.552, and it is better in every class except paraphrase, where both are equal.
- **Hybrid does not beat full-text on this data.** Overall, full-text has recall 0.706 and nDCG 0.709 against 0.700 and 0.698 for hybrid, and MRR is 0.723 against 0.725: a tie at the precision of 47 queries. Per class, full-text is better on `keyword` (recall 1.000 against 0.954; MRR is 1.000 for both) and slightly on `attribute_feature` (recall 0.862 against 0.854, MRR 0.923 against 0.887); hybrid is slightly better on `filtered` (0.910 against 0.900), where full-text returned nothing for one query. A likely reason, a hypothesis that was not tested: for a model name the vector list brings in listings that merely look similar to the hashing embedder, and RRF gives them a place among the exact matches.
- What hybrid does buy is robustness: it returned something for every query (0 empty results against 12 for full-text with AND semantics), and it never did much worse than the better branch on a class. Whether it is the better default depends on queries that this set does not contain.
- The paraphrase class fails for every mode (recall 0.000 to 0.027, against about 0.07 for a ranking with no information, see above). That is the intended result for a lexical embedder: the queries share no content words with the relevant descriptions, so neither branch can connect them. The vector branch scoring *below* the no-information level is not explained; a hypothesis, not tested, is that the stop words of the query pull it towards listings with the same function words. These 11 queries are what a semantic embedder has to improve on, and the first thing to repeat when one replaces the fake.
- Latency of hybrid is about twice that of vector at this size and about four times higher on the filtered class (11.7 ms against 2.7 ms median): the filtered HNSW scan with iterative scan is the cost described in ADR 0044, now paid by the vector list.

What they do not show:

- Nothing about real users, real queries or real listings. 47 queries written by the author of the search, over templated descriptions, with relevance rules built from the same templates; the keyword and feature queries are close to tautological for lexical search, which is why full-text reaches 1.000 on keywords.
- Nothing about semantic search: the vector branch is a bag-of-words hash with 256 dimensions and collisions. "Vector search beats / loses to full-text" cannot be concluded from here.
- No statistical significance. Differences below about 0.02 between configurations are not distinguishable at 47 queries (one query is worth 0.02 of a mean over all, 0.08 to 0.1 of a class); the parser, `k` and N choices rest on that and on convention (`k = 60`), except the clear effects (small `k` is worse, shallow candidate lists are worse).
- The attribute columns (body type, transmission, fuel type) are not in the `tsvector`, so a full-text query can only find them through the words the description happens to contain; this favours neither branch consistently and it is a design choice, not a measurement.
- Latency is one machine, one client, after a warm-up call, one run.

## Re-running on another embedder

Change `EMBEDDING_PROVIDER`, re-embed (`make embed ARGS="--sync --all"`), and run `make retrieval-eval`: the golden set does not depend on the embedder. Replace the tables above and the defaults with new measurements; the paraphrase class is where a difference is expected.
