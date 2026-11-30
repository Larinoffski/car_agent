# 0073. Logs are JSON lines with correlation ids in deployed environments

## Status

Accepted

## Date

2026-11-30

## Context

Every environment writes logs to stderr (`LOG_CHANNEL=stderr`, ADR 0022). The readable line format is good at a terminal and poor for a log platform: the exception trace is several lines, and the request id sits inside a JSON blob at the end of the line. The request id is already in the log context (`AssignRequestId`, ADR 0064); the conversation a request belongs to was not. A log search for "everything that happened in this conversation" had no field to use.

## Decision

- The `stderr` channel in `config/logging.php` takes its formatter from one variable, `LOG_FORMAT`: `json` or `line`. Unset, it is `json` when `APP_ENV` is `staging` or `production` and `line` in every other environment. The committed environment files are not changed (ADR 0003): the default lives in the config file, and a developer overrides it for one process with the variable.
- `json` uses `App\Shared\Logging\StructuredLogFormatter`: one object per line with `timestamp`, `level`, `message`, `environment`; `request_id` and `conversation_id` at the top level when the context has them; `context` and `extra` for the rest; an exception as an `exception` object with class, message, code, file (with the line) and a `trace` list.
- The conversation's public id is put into the log context where a conversation is looked up or created (`Conversation::byPublicId`, `Conversation::lockedByPublicId`, `ConversationService::turn`). The Context facade is bound scoped, so Octane drops it after each request; nothing is stored in a singleton or a static property.
- Personal data stays out of the context: only ids are added. Message text, contact details and tool input are not logged (ADR 0064 and its tests); a test checks that contact details of a chat message appear in no line of the request.

## Alternatives considered

- Edit the committed staging and production environment files to set a formatter: forbidden to agents (ADR 0003) and a second place to keep in step with the code.
- Make JSON the format everywhere: unreadable in a terminal, where the local stack is mostly looked at.
- Monolog's `JsonFormatter` as it is: puts the correlation ids under `extra` and the channel and level in different shapes; a log platform would need a mapping for each field.

## Consequences

- The conversation's public id is its only credential (ADR 0057), and it now appears in the logs. Whoever can read the logs can read the conversations of the requests logged. The log store must be access-controlled like the database, and its retention should not exceed the conversation retention (30 days, `conversations:purge`). This is a cost of the decision, not a mitigation of it.
- An artisan run that works per conversation does not set the field unless it goes through `Conversation::byPublicId`; none of the current commands does.
- `LOG_STDERR_FORMATTER` of Laravel's stock config is no longer read.
