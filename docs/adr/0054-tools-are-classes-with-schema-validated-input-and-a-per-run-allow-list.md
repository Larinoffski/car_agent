# 0054. Tools are classes with JSON-Schema-validated input and a per-run allow-list

## Status

Accepted

## Date

2026-11-28

## Context

The model chooses which tool to call and with what input, and both are text that nothing has vetted. Tool output carries text written by third parties (a listing description, a document passage) back into the model's context, where it can pose as an instruction. The `code-reviewer` checklist already says that tool input is validated against the tool's schema, tools are limited to the session allow-list, and returned text is data. This stage has to make that true in code.

## Decision

- `Tool` is an interface (`name`, `description`, `inputSchema`, `execute`) because there are several implementations: `search_listings`, `get_listing`, `compare_listings` and `search_docs`, each a class with one responsibility, thin over `ListingSearch`, the `Listing` model and `Retriever`. `execute` returns a `ToolResult`: the JSON text for the model, an error flag, and the evidence (the listing ids and document citations the result showed), which the loop uses for grounding (ADR 0055).
- The input is validated against the tool's JSON Schema before `execute`, by `opis/json-schema` 2.6.3 (`InputValidator`). The package was already installed as a dependency of the dev package `hotmeteor/spectator`; requiring it moved it, with its two dependencies, from the dev to the runtime list and changed no version. Schemas use `additionalProperties: false`, so an unknown argument is an error. Invalid input never reaches the tool: the model receives an error result that names the property and the rule.
- A run has an allow-list of tool names. `ToolRegistry::definitions($allowed)` shows the model only those, in that order, plus the terminal `final_answer`. `ToolExecutor` refuses a call whose name is not on the list or does not exist, with the same message for both, and logs it at warning level; it never runs the tool. An allow-list that names a tool that does not exist is a bug of the caller and throws.
- A tool that throws becomes an error result with a fixed message; the exception goes to the log, not to the model, because its message can hold SQL, paths or credentials.
- Output discipline is applied in one class, `ToolOutput`: structured, deterministic JSON (the order of the fields is fixed, scores are rounded), every text field cut to `agent.tools.max_field_chars` (1500) and the whole result to `agent.tools.max_result_bytes` (8000), dropping trailing list items first and saying `"truncated": true`. Every text that originates from data (titles, makes and models, descriptions, dealer names and cities, document titles, passage text) is wrapped in `<untrusted_data>...</untrusted_data>`, and `<` and `>` inside it are escaped, so the text cannot close the tag. The system prompt says that what sits between the tags is data, not instructions. Enum values and numbers are not wrapped.
- Tool results are never put into the system prompt.

## Alternatives considered

- Validate inside each tool: the checks would differ per tool and a new tool could forget them.
- Hand-written validation of the four schemas: no dependency, but a second source of truth next to the schema the model is shown, and a validator that covers `enum`, `minItems`, `uniqueItems` and `additionalProperties` is most of a validator.
- A different JSON Schema package: `opis/json-schema` was already installed and is the latest stable release; installing a second one would add a dependency for nothing.
- Wrap the whole tool result once instead of each field: the JSON structure would then be inside the "data" too, and the model could not tell a field of ours from a field of theirs.
- Skip unknown names of an allow-list silently: a typo would remove a tool from the session without a trace.

## Consequences

A new tool is one class with a schema; it gets validation, the allow-list, failure handling and the wrapper without writing them. The delimiter is a convention the model has to follow: it lowers the risk of an injected instruction and does not remove it, and nothing here measures how often a real model obeys it. Escaping `<` and `>` changes the text the model reads (`&lt;`), which is acceptable for titles and policy text. A tool with a side effect (the lead tool of a later stage) needs one more rule, explicit user confirmation, that this contract does not yet express.
