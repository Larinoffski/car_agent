# Runbook: rotate the model provider key

The keys are `ANTHROPIC_API_KEY` (with `LLM_PROVIDER=anthropic`) and `OPENAI_API_KEY` (with `LLM_PROVIDER=openai` or `EMBEDDING_PROVIDER=openai`), listed in `envs/secrets.env.example` (ADR 0013, ADR 0031). **Today no code reads either key.** The adapters are stubs that throw `DriverNotImplemented` (`App\Shared\Llm\AnthropicLlmClient`, `OpenAiLlmClient`, `OpenAiEmbedder`), a search of `app` and `config` finds no use of the variable names, and the stack runs on the `fake` and `rule_based` clients. This runbook is the procedure for when a real adapter exists; the steps that depend on one (what an invalid key looks like in `llm_calls`) are marked. The trace and the usage report are described in [../observability.md](../observability.md).

## Where the key lives

| Environment | Where | Who sets it |
|---|---|---|
| `local` | the local secrets file (`envs/secrets/local.env`, ignored by git), only if a real key is wanted; otherwise the obviously fake `mock` from `envs/mock.env` | the developer |
| `test` | nowhere: no secrets (ADR 0012); the mocked key of `envs/mock.env` is not a secret | nobody |
| `staging`, `production` | the platform's secret store, injected into the container at deploy time (ADR 0013); never a file on disk, never the repository. How it is stored on AWS is a design item: [../deployment-aws.md](../deployment-aws.md) | whoever deploys |

A real value overrides a mock because of the load order (`envs/README.md`). The key is a container environment variable: a running container does not see a changed value, so a rotation always ends with containers being started again.

## When

- A scheduled rotation.
- A person with access to the key left.
- The key may have leaked (below: do the leak steps first).

## Rotate without downtime

The aim is that two keys are valid for a while, so that no request is sent with a key the provider already refused. Whether the provider allows two active keys at once is **(to be checked)** with the provider; if it does not, there is a short window of failed calls, and the retries and the fallback model (ADR 0065) absorb only part of it.

1. Create a new key at the provider. Keep the old one active.
2. Store the new key where the environment keeps it (table above). For `local`: replace the value in the secrets file.
3. Start the containers again so they read it: locally `make up` (compose recreates the containers whose environment changed). In a deployed environment, a rolling update of every service that calls the provider: the web service, the consumer and the scheduler (the relay and the consumer do not call a model today, but a future job might); each new task starts with the new value, the old tasks drain.
4. Verify (below) while the old key is still valid.
5. Revoke the old key at the provider.
6. Verify again after the revocation: a task that was missed still holds the old key and now fails.

## Verify

Every model call attempt is a row in `llm_calls` ([../observability.md](../observability.md)).

```sh
make usage ARGS="--since='15 minutes ago'"
```

Look at the calls and the error share of the model after the restart. Then, for the cause of any error, from the shell:

```sh
docker exec car_agent-postgres-1 sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT error_class, count(*), max(created_at) FROM llm_calls WHERE created_at > now() - interval '"'"'15 minutes'"'"' GROUP BY 1 ORDER BY 2 DESC"'
```

- Good: new rows after the restart, `error_class` empty or at its usual level, tokens and a cost where the model has a price.
- Bad: a run of failed attempts right after the restart. Which `error_class` a refused key produces depends on how the real adapter maps the provider's answer; the contract only says it must throw one of the typed failures (`LlmRequestRejected`, `LlmRateLimited`, `LlmServerError`, `LlmTransportError`), so it is **(to be checked)** when the adapter exists. A refusal that is mapped to a retryable class shows up as `attempt` above 1 and `is_fallback` rows.
- Follow one request: send a chat message with a request id and read its rows (the example is in [../observability.md](../observability.md)):

  ```sh
  curl -s -X POST http://127.0.0.1:8080/api/v1/chat -H 'Content-Type: application/json' -H 'X-Request-Id: rotate-check-1' -d '{"message":"family suv"}'
  make artisan CMD="llm:usage"
  ```

  and `SELECT attempt, is_fallback, model, error_class, latency_ms FROM llm_calls WHERE request_id = 'rotate-check-1' ORDER BY id`. The same id is in the log lines of the request (the `request_id` field).
- The old key is dead for real only when the provider's own console shows no use of it after the revocation. The application cannot tell that: it knows its own calls, not the provider's.

## If the key leaked

The key is burned the moment it is exposed, whatever is done to the place it was exposed in.

1. **Revoke it at the provider first**, before creating the new one. A short outage is better than continued use by someone else. The retries and the fallback model do not help against a revoked key; expect failed runs until step 2 is deployed.
2. Create a new key and rotate as above, steps 2 to 4 and 6.
3. Look at the provider's usage for the period the key was exposed. `llm:usage` shows only what this application called through the `LlmClient` binding ([../observability.md](../observability.md), "Limits and retention"): spend by someone else is not in it, and it cannot show it.
4. Find where it leaked. If it was committed, removing it from a later commit or rewriting history does not un-leak it; the secret scan of CI (`secrets` job in `.github/workflows/ci.yml`) is there to catch it before a merge. If it was printed in a log, note that the application is written not to log provider request or response text (ADR 0064) and masks the messages of `LlmException`; a message of any other throwable is never logged. That is a design and tested property of this repository, not a proof for the logs of a real adapter: check them. The log store can also be searched for the key's prefix.
5. If conversations may have been read through the same exposure, remember that the conversation id is a credential (ADR 0057) and it appears in the JSON logs (ADR 0073): a log leak is also a conversation leak.
6. Record what happened and when the old key was revoked.

## What is safe

- Rotating while traffic flows, if the provider keeps both keys valid for the overlap: no request uses a key that is refused.
- Rotating `local` or `test`: nothing real depends on it.
- Running `llm:usage`: it reads `llm_calls` and writes nothing.

## What is not

- Rotating in the repository: the key never goes into a committed file, not even `envs/mock.env`, which holds fake values only.
- Trusting `llm:usage` as the provider's bill: the prices in `config/llm.php` are placeholders and unpriced calls are not in the cost.
- Revoking the old key before every task runs the new one: those tasks fail until they are replaced.
