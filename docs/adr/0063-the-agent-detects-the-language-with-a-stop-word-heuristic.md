# 0063. The agent detects English, French or Spanish with a stop-word heuristic

## Status

Accepted

## Date

2026-11-29

## Context

Listing search now runs per language (ADR 0061). The agent has to pick the language of a search when the model does not say, and the language of the fixed fallback answer (an earlier review flagged that it was English whatever the user wrote). The model can set the language of a search itself through the tool schema, but the code needs a default and a fallback that do not depend on a model that has just failed.

## Decision

`App\Modules\Agent\Language\LanguageDetector::detect(string): Language`, a static, deterministic, stateless function: it counts the words of the text in a short list of stop words and car words of each of English, French and Spanish, and the letters and marks that only one language has (`ñ ¿ ¡ á í ó ú`; `à â è ê ë î ï ô û ù ç œ`), and returns the language with the most points. **It is a heuristic**; when it is unsure (no point, or a tie for first place, including French against Spanish) it returns English, the default of the application. Words the languages share are in no list. Its confusions are documented (docs/multilingual.md) and pinned by tests.

It is used in three places: `search_listings` defaults its `language` argument to the language detected in the `query` the model wrote (the argument is an optional enum the model may set); `AgentLoop` picks the fallback answer (English, French or Spanish) from the language of the user's message; the rule-based stand-in model passes the language through. The system prompt (version `agent-v3`) tells the model to answer in the language of the user, write the search query in that language and set `language`.

## Alternatives considered

- **Ask the model to detect it (no code).** Rejected for the fallback, which runs when the model failed, and for the default, which should not need a model call.
- **A language-identification library (n-gram models).** More accurate on long text and on many languages. Rejected: a dependency for three languages and short queries, on which stop words and diacritics are about as good; and the hard rules forbid adding a package without need.
- **Detect from the `Accept-Language` header.** Rejected: the chat API has no such contract, it describes the browser and not the text, and the agent has to work from the message.
- **A `lang` field on the chat request.** Would be exact. Not done: it changes the chat contract, and the user of a chat does not choose a language, they write in one. It remains an option if the heuristic proves too weak.

## Consequences

- Short or mixed queries can be misread (a one-word French query reads as English; a name with a diacritic reads as French), which costs a search in the wrong language, not a wrong answer: the model sees which language was searched in the tool result and can search again with `language` set.
- Any other language is English, French or Spanish to the detector.
- No dependency, no model call, no state: safe under Octane.
