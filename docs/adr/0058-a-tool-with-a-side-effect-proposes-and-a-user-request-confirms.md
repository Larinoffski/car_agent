# 0058. A tool with a side effect proposes, and a request made by the user confirms

## Status

Accepted

## Date

2026-11-28

## Context

`create_dealer_lead` writes a record that a dealer will act on, from text the model produced. The model reads text written by users, dealers and document authors (ADR 0054), any of which can claim that "the user confirmed". A prompt that asks the model to wait for confirmation is a request, not a guarantee: whatever the model can be talked into must not be able to create a lead.

## Decision

- The tool never creates a lead. `execute` checks the input (schema; no blank field and no control character in the contact fields; the email appears verbatim in a message the user wrote in this conversation; the listing exists and is `active`; the listing id was returned by a tool earlier in this conversation) and returns a `ToolResult` that carries a `PendingActionProposal` (type, payload, summary). The text the model receives says that nothing was sent and that the user must confirm; it does not repeat the contact details.
- The `Tool` contract changed in two small ways: `ToolResult` has an optional `pendingAction`, and a tool that needs to know what the conversation showed to the model, or what the user wrote, implements `SeesEvidence::withEvidence(PriorGrounding)`, which returns a copy that holds it. `ToolExecutor` gives such a tool the ids and citations of earlier turns and of earlier calls of the run, and `PriorGrounding::userTexts`, the user's own messages of the conversation (the stored turns and the current message, never tool results or notices). The loop does not know any tool by name.
- The conversation service stores each proposal of a run as a row of `pending_actions`; a new proposal replaces the pending one (status `replaced`), and a partial unique index allows one `pending` row per conversation. A proposal expires after `agent.actions.expires_after_seconds` (900).
- Confirmation is an HTTP call made by the user: `POST /api/v1/chat/{conversation_id}/actions/{action_id}/confirm` (and `.../decline`). The model has no tool for it and a chat message cannot trigger it. `PendingActionService::confirm` is the only code that creates a `Lead` (a test searches `app/` for any other), and does so in one transaction with marking the action `confirmed` and linking it (`pending_actions.lead_id`, unique). It locks the conversation row (and refuses a conversation that is busy with a turn), so a repeated or concurrent confirm finds the action confirmed and returns it: one lead.
- An action that is declined, replaced, expired or failed cannot be confirmed (409, or 410 for an expired one); an action of another conversation is 404. The listing is checked again at confirmation: a listing sold or deleted in the meantime gives 409 and the action is marked `failed`.
- The outcome (confirmed, declined, expired, failed) is stored as a user-role message starting with `[action outcome]`, without contact details, after the messages of the turn that proposed it, so the next turn of the model sees it. The system prompt (version `agent-v3`) explains it and tells the model to trust it, so the marker is reserved: it is the constant `SystemPrompt::OUTCOME_MARKER`, used by the prompt and by the service that writes the notice, and `ChatRequest` refuses (422) a chat message that begins with it (any letter case, after white space). A user cannot make the model believe that a request exists.

- Contact details are personal data. An action that ends without being confirmed (declined, replaced, expired, failed) is scrubbed: the payload keeps only the listing id and the summary becomes a neutral line; type, status and times stay. A `QueryException` from the insert of a lead is caught and rethrown without the SQL, so the bound values cannot reach the log. `conversations:purge` deletes old conversations, a confirmed action with them; the lead is kept (see `docs/agent.md` for where every copy lives and for the retention rule).
- `failed` is terminal: a failed action is not retried; the user asks again and the model makes a new proposal.

## Alternatives considered

- Ask the model to confirm in text, then create the lead on its next call: the confirmation would be a model decision, which is exactly what must not decide.
- A confirmation tool that the model calls when the user says yes: same problem; "yes" arrives as text the model interprets.
- Create the lead as `draft` and promote it on confirmation: a lead would exist from an unconfirmed proposal, and everything that reads leads would have to remember to skip drafts.
- Check the name of the tool inside the loop: it would make the loop know a tool; the contract extension serves any later tool with a side effect.

## Consequences

A prompt injection can at most make the model propose a request, which a person then sees in full and can decline; it cannot make one. The guarantee holds only as long as no other code creates leads and the confirm endpoint stays a person's call: when authentication arrives (ADR 0037), confirmation should also check that the caller owns the conversation. In the MVP the conversation id is the only credential, so whoever holds it can confirm. A confirmation or a decline made while a turn of the same conversation is running is answered 409 with `Retry-After` (ADR 0057), so the client retries after the run and an outcome notice never lands in the middle of one. The user sees the summary stored when the action was proposed, not a live view of the listing; the listing is checked again only at confirmation, and that check is not locked against a concurrent sale: a listing sold between the check and the insert still gets a lead (the listing row is not locked, and a lead for a just-sold car is an acceptable race in the MVP). The test that searches `app/` for other creators of a lead is a tripwire for the common patterns (`Lead::create`, `new Lead`, the factory, `DB::table('leads')`), not a proof: it cannot see a lead created through a relation, a raw statement or a variable class name.
