# 0062. The Translator is a swap point; the default is a glossary stand-in for machine translation

## Status

Accepted

## Date

2026-11-29

## Context

Translating listings (ADR 0061) needs a translation service, and the stack has no provider key and must run offline (ADR 0022: the defaults need no service or secret; ADR 0032: contracts are provider-neutral). The pipeline, the French and Spanish full-text search and the cross-language retrieval still have to be built, tested and measured.

## Decision

`App\Shared\Translation\Translator` is a contract in `app/Shared`: `translate(list<string> $texts, Language $from, Language $to): list<string>` (a batch in, the same number of texts out) and `model(Language $to): string`, a version string stored next to every translation (`listing_translations.translator_model`) so that a change of translator or of glossary makes the stored translations stale, as the embedder's model string does for vectors (ADR 0043). One environment variable, `TRANSLATION_PROVIDER` (`config/translation.php`), selects the implementation, bound in `SharedServiceProvider`:

- `glossary` (default): `GlossaryTranslator`, **a mock of machine translation, not a translator**. It translates English into French and into Spanish word by word and phrase by phrase from a committed glossary per language (`resources/translation/glossary-en-fr.json`, `glossary-en-es.json`), longest entry first, keeps the tokens it does not know, keeps the capital of an initial letter, is deterministic and has no state. The output is not fluent: no grammar, no agreement, English word order where there is no phrase. Its model string is `glossary-en-<language>-<8 hex digits of a hash of that glossary>`, so editing one glossary makes only that language stale. The glossaries are built from the vocabulary of the listing seeder; coverage is measured (docs/multilingual.md).
- `llm`: a stub that throws `DriverNotImplemented`, like the other unimplemented drivers (ADR 0022).

The mock is described as a mock in its class comment, in docs/multilingual.md and here.

## Alternatives considered

- **A real provider driver now.** Rejected: no key, no network in the default stack, and the stack must run and be tested offline.
- **A fake that returns the input unchanged, or a marker such as `[fr] text`.** Simpler. Rejected: the text search configurations stem real French and Spanish words, the golden sets need text in the language to be searched, and the comparison with the English index (the cross-language baseline) needs the two languages to differ.
- **A model string that is a constant.** Rejected: an edit of the glossary would not invalidate the stored translations. A content hash does it with no one remembering to bump a version.
- **One glossary for both languages (one file with a column per language).** Rejected: the translator should not know which languages exist; one file per language keeps the data per language and the code one path, and a new language is a new file and a config line.

## Consequences

- The whole translate-at-write pipeline runs and is tested without a provider.
- Search quality in French and Spanish measures the pipeline and a lexical embedder, not translation quality; the numbers must not be read as a prediction for a real translator.
- Swapping in a real translator is one class and one `match` arm; the job, the storage and the search do not change. Its `model()` should name the provider model so a change re-translates.
- The glossary is hand-written vocabulary of the seeder: it translates the synthetic descriptions well and real listings badly.
