# 0073. Logs are JSON lines with correlation ids in deployed environments

## Status

Accepted

## Date

2026-11-30

## Context

Every environment writes logs to stderr (`LOG_CHANNEL=stderr`, ADR 0022). The readable line format is good at a terminal and poor for a log platform: the exception trace is several lines, and the request id sits inside a JSON blob at the end of the line. The request id is already in the log context (`AssignRequestId`, ADR 0064); the conversation a request belongs to was not. A log search for "everything that happened in this conversation" had no field to use.

## Decision

- The `stderr` channel in `config/logging.php` takes its formatter from one variable, `LOG_FORMAT`: `json` or `line`; any other value stops the application with an exception that names the variable and the allowed values (a typo such as `jsno` would otherwise select the readable format in production). Unset, it is `json` when `APP_ENV` is `staging` or `production` and `line` in every other environment. The committed environment files are not changed (ADR 0003): the default lives in the config file, and a developer overrides it for one process with the variable.
- `json` uses `App\Shared\Logging\StructuredLogFormatter`: one object per line with `timestamp`, `level`, `message`, `environment`; `request_id` and `conversation_id` (a hash of the conversation's public id, see below) at the top level when the context has them; `context` and `extra` for the rest; an exception as an `exception` object with class, message, code, file (with the line) and a `trace` list. The formatter never writes a raw exception message, for the exception or any `previous`: an arbitrary message can hold bound SQL values, user text or a provider response. The message field comes from the helpers that already apply the project's rule (ADR 0064): the sanitised message for an `LlmException` (`LlmErrorText::of`) and for the payload-free event exceptions, and otherwise the short class name with the code or SQLSTATE (`FailureText::of`). The trace holds `file:line` only, no argument values. So no call site can leak by passing an exception. The formatter never throws into the caller (on any failure it writes a fixed minimal JSON line) and cuts a string longer than 4096 characters with a visible `[truncated N chars]` marker.
- A correlation value for the conversation is put into the log context under `conversation_id` where a conversation is looked up or created (`Conversation::byPublicId`, `Conversation::lockedByPublicId`, `ConversationService::turn`). It is the first 16 hex characters of `hash('sha256', <public id>)`, computed in one place, `Conversation::logId()`. The public id itself never enters the context: the context is written into every log line and dehydrated into queued job payloads and `failed_jobs`, and the public id is the conversation's only credential (ADR 0057). Support derives the value from a public id to search the logs: `printf '%s' <public id> | sha256sum | cut -c1-16`. The Context facade is bound scoped, so Octane drops it after each request; nothing is stored in a singleton or a static property.
- A long-lived console process clears the log context at the start of each unit of work: `NotifyDealer::handle` (the per-message handler of `leads:notify-dealer`) per message and `OutboxRelay::relay` per event (`Context::flush()`), so a later iteration cannot log an earlier one's `conversation_id`. The queue worker restores and flushes the context per job itself; the other commands (`conversations:purge`, the prune commands) are single-shot.
- Personal data stays out of the context: only ids are added. Message text, contact details and tool input are not logged (ADR 0064 and its tests); a test checks that contact details of a chat message appear in no line of the request.

## Alternatives considered

- Edit the committed staging and production environment files to set a formatter: forbidden to agents (ADR 0003) and a second place to keep in step with the code.
- Make JSON the format everywhere: unreadable in a terminal, where the local stack is mostly looked at.
- Monolog's `JsonFormatter` as it is: puts the correlation ids under `extra` and the channel and level in different shapes; a log platform would need a mapping for each field.

## Consequences

- Log readers (a wider group than the users of the chat API) cannot read or continue a conversation from the logs: the value is a one-way hash. The cost is that a lookup needs the public id first, hashed as above; a log line cannot be turned back into a conversation. 64 bits are enough to correlate lines of one conversation, not to be treated as a unique key.
- An artisan run that works per conversation does not set the field unless it goes through `Conversation::byPublicId`; none of the current commands does.
- `LOG_STDERR_FORMATTER` of Laravel's stock config is no longer read.
