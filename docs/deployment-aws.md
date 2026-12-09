# Deployment on AWS: a design

**This is a design. No deployment exists, none was made, and nothing in this document was checked against AWS.** What is said about this repository (commands, variables, signals) was read from the code and the other documents; what is said about AWS services is from general knowledge and is marked **(to be checked)** wherever a concrete behaviour, limit or availability matters. No prices, instance sizes or capacity numbers are given: none was measured or looked up. The decision to target AWS is [ADR 0074](adr/0074-deployment-target-and-shape.md), Proposed.

## Shape

```mermaid
flowchart LR
    client([clients]) -->|HTTPS| alb[Application Load Balancer]
    alb -->|"/up health check"| web

    subgraph vpc["VPC, private subnets"]
        subgraph web["ECS service: web (one runtime per service)"]
            nginx[nginx task container] --> app["app task container<br/>php-fpm or Octane on FrankenPHP"]
        end
        sched["ECS service: scheduler<br/>schedule:work, 1 task"]
        relay["ECS service: relay (optional)<br/>outbox:relay"]
        cons["ECS service: consumer<br/>leads:notify-dealer"]
        mig["one-off task: migrate --force<br/>then app:ready"]
        rds[("RDS for PostgreSQL<br/>pgvector")]
        mq{{"Amazon MQ for RabbitMQ"}}
        redis[("ElastiCache Redis<br/>only if Redis drivers are chosen")]
    end

    app --> rds
    sched --> rds
    relay --> rds
    relay -->|"publish lead.created"| mq
    mq -->|"lead.created"| cons
    cons --> rds
    cons -->|mail| mail["mail transport (not chosen)"]
    mig --> rds
    app -.-> redis
    app -.->|"LLM, embeddings: stubs today"| ext["model provider API"]

    sm["Secrets Manager / SSM"] -.->|"injected at task start"| web
    sm -.-> sched
    sm -.-> cons
    web -->|"stderr, JSON"| cw[CloudWatch Logs]
    sched --> cw
    cons --> cw
    cw --> alarms["metric filters and alarms"]
```

## Components

| Part | AWS service | What the repository says about it |
|---|---|---|
| `web` | ECS on Fargate behind an Application Load Balancer | The image targets `fpm-prod` or `frankenphp-prod` (`APP_RUNTIME`, ADR 0018). nginx fronts every runtime (ADR 0019): in a task, nginx and `app` are two containers. The nginx server block reaches `app` by the host name `app` (`docker/nginx/runtime/*.conf`); containers of one Fargate task share a network namespace, so that name has to resolve to the loopback address, or the configuration has to be mounted with another target. Whether the task definition can do the first on Fargate is **(to be checked)**. |
| `scheduler` | ECS service, desired count 1 | `php artisan schedule:work` (what the local `scheduler` profile runs). It runs `outbox:relay --once` every minute and `conversations:purge --force` and `events:prune --force` daily (`routes/console.php`). Two schedulers would run each command twice: the relay is safe that way (`FOR UPDATE SKIP LOCKED`, [events.md](events.md)); the same was not checked for the two purge commands, so keep the count at 1. An alternative is a scheduled one-off task running `schedule:run` every minute **(to be checked)**. |
| `relay` (optional) | ECS service | `php artisan outbox:relay` without `--once`, for lower latency than the scheduler's minute. Several relays side by side are safe ([events.md](events.md)). Not needed while a minute of delay is acceptable. |
| `consumer` | ECS service, desired count 1 or more | `php artisan leads:notify-dealer`. It exits when the broker connection is lost, by design (ADR 0069): the service scheduler restarts a stopped task, which is its supervisor, as `restart: unless-stopped` is locally. The stop grace period must cover the message in hand (the command stops after it on SIGTERM). |
| database | RDS for PostgreSQL | See "The database". |
| broker | Amazon MQ for RabbitMQ | `EVENT_BUS_DRIVER=rabbitmq`; `RABBITMQ_HOST`, `RABBITMQ_PORT`, `RABBITMQ_VHOST`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD` (`config/eventbus.php`). The topology is declared by `events:declare-topology` (idempotent), once per broker and after a change of the retry delay ([events.md](events.md)). Whether the managed broker's RabbitMQ version and TLS port suit `php-amqplib` as configured here is **(to be checked)**; the connection code has no TLS option today, so a broker that only offers TLS needs a change to `RabbitMqConnection`. |
| cache, queue, sessions | ElastiCache for Redis, only if chosen | The defaults are `database` for queue, cache and session (ADR 0022). Redis is an option (`predis`; Horizon, ADR 0034), not a requirement. The rate limiters count in the cache store, so with several `web` tasks the `database` store is shared through PostgreSQL and a Redis store through ElastiCache. Without Redis nothing is deployed for it; with it, Horizon would be one more service. |
| secrets | Secrets Manager or SSM Parameter Store | See "Secrets". |
| logs and alarms | CloudWatch Logs, metric filters, alarms | See "Logs and alarms". |

The scheduler, consumer and relay run the same image as `web`, with another command. The local overlay does the same with `extends` of the `app` service.

## The database

- RDS for PostgreSQL, with the `vector` extension. **The constraint: the extension, in a version that has what the code uses, must be available on the PostgreSQL version RDS offers.** The code relies on HNSW indexes and on `hnsw.iterative_scan` (`config/vector.php`: `VECTOR_ITERATIVE_SCAN`, default `relaxed_order`), which is a pgvector 0.8 feature; the repository is built and measured with pgvector 0.8.7 on PostgreSQL 18 (ADR 0016). Whether RDS offers PostgreSQL 18, and pgvector 0.8 or later on it, is **(to be checked)**. Versions are frozen in this project: if RDS does not offer the pair, the answer is to wait or to choose another host for PostgreSQL, not to lower the requirement.
- The extension is created by `docker/postgres/init.sql` locally, and by no migration. On RDS a privileged step has to run `CREATE EXTENSION IF NOT EXISTS vector` once per database (which role may do it is **(to be checked)**). `php artisan app:ready` reports a missing extension.
- Migrations are one-off tasks (below). Only the primary is written; read replicas are not used by the code.
- `database/migrations/2026_11_29_150000_replace_listing_list_indexes.php` builds and drops indexes `CONCURRENTLY` outside a transaction and **must run as a single deploy step**: two `migrate` runs at once would drop each other's in-progress build (ADR 0070). It waits for older transactions on `listings` and has no timeout, so a long transaction delays it. On a table that is already large, run it in a quiet window and watch it.
- After mass deletes or rollbacks on a table with an HNSW index, the table must be vacuumed, or a vector search can miss rows: [runbooks/reindex-embeddings.md](runbooks/reindex-embeddings.md).
- Backups, multi-AZ, storage sizing and parameter groups were not designed. The size of the data is known only for the synthetic local set (20000 listings); no figure for a real one exists.

## Secrets

The keys of `envs/secrets.env.example` are `APP_KEY`, `DB_PASSWORD`, and the optional `ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD` (ADR 0013: deployed secrets come from the platform's store, never from files). In a task definition each becomes a container secret that points at a Secrets Manager secret or an SSM parameter, read through the task execution role at task start. Rotating a key means a new task start: [runbooks/rotate-llm-key.md](runbooks/rotate-llm-key.md). Details of the injection syntax and the IAM policy are **(to be checked)** and not written here.

Non-secret configuration is the committed environment file of the environment (ADR 0010): in a deployed task it would be the task definition's `environment`, kept in step with those files by the pipeline. How the pipeline does that is open (below).

## Migrations and `app:ready`

Before a service update, a one-off ECS task from the new image runs `php artisan migrate --force`, then `php artisan app:ready`, which exits non-zero while a migration is pending, the database is unreachable, the `vector` extension is missing, a driver does not resolve or a stand-in (the fake or rule-based model client, the hashing embedder, the glossary translator, the log event bus) is bound in `staging` or `production`; `--allow-stand-ins` accepts the stand-ins knowingly (an environment that deliberately runs with some of them), and the command still prints which are bound. The services are updated only if the task succeeded. A migration that is not backward compatible with the running version is a decision for its author: this project has no expand-and-contract policy.

## Health checks

- The ALB target group checks `GET /up` (Laravel's health route; 200 once the framework boots). It does not touch the database, so a target stays healthy with the database down: the failure shows in the 5xx alarm. The target group's path, interval and thresholds are **(to be checked)**.
- `app:ready` is the deploy gate, not a load balancer check: it opens a database connection and resolves the configured drivers, so it is too heavy and too coupled to the database to run every few seconds.
- The scheduler and consumer have no HTTP port. A container health check for them is not designed; the consumer's liveness is the depth of its queue (below).
- Behind an ALB the application sees the ALB as its peer. `bootstrap/app.php` trusts forwarded headers from private ranges only, and nginx overwrites `X-Forwarded-For` with `$remote_addr`, which would be the ALB's address: the client address would be lost (rate limits by address would count the ALB). See "Open questions".

## Logs and alarms

Tasks write JSON lines to stderr: the `staging` and `production` default (ADR 0073, `LOG_FORMAT`). The `awslogs` log driver sends container output to CloudWatch Logs **(to be checked)**. A line carries `level`, `message`, `environment`, `request_id`, `conversation_id` and, for an exception, class, message and trace in fields, so a metric filter or a Logs Insights query can select on them **(to be checked)**. The conversation id is a credential (ADR 0057): the log group needs access control like the database, and a retention no longer than the conversation retention (30 days).

Signals the project already produces, and where they come from:

| Signal | Source in this project | Alarm |
|---|---|---|
| Parked outbox events | `outbox_events` rows with `failed_at` set; the relay logs `Outbox event parked after too many failed publishes` at error level once | A metric filter on that message; or a query on the table ([events.md](events.md)) |
| Dead-letter queue depth | `leads.notify_dealer.dlq`, the RabbitMQ queue; the consumer logs `Event handling failed, giving up` and `Poison message moved to the dead-letter queue` | Amazon MQ's queue metrics in CloudWatch, if it exports one per queue **(to be checked)**; else a metric filter on the two messages. Response: [runbooks/replay-dlq.md](runbooks/replay-dlq.md) |
| Model call errors and cost | `llm_calls`: `error_class`, `cost_micros`; `php artisan llm:usage` ([observability.md](observability.md)) | None can be derived from logs alone: the table is the source. A scheduled task that queries it and publishes a metric is a design item, not written. The cost ceiling per conversation is a limit, not an alarm |
| 5xx | The ALB's `HTTPCode_Target_5XX_Count` and `HTTPCode_ELB_5XX_Count` **(to be checked)**; application errors at level `error` in the log | Alarm on the ratio to the request count |
| Unpriced model calls | The warning `A model call has no price in config/llm.php` | Metric filter; it means the price table is behind the models in use |
| Consumer not running | No project signal | Queue depth growing with no consumer: Amazon MQ metrics, or the ECS service's running task count **(to be checked)** |

There is no metric export in the application and no tracing SDK (docs/observability.md). Everything above is built on logs, the database and the platform's own metrics.

## `staging` and `production`

The two compose overlays differ only in the env files they name (`compose.staging.yaml`, `compose.production.yaml`): both build the `*-prod` target and require `APP_KEY`. The contents of the two committed environment files were not compared for this document. In code, one difference is known: `LLM_PROVIDER=rule_based` refuses to start in `production` (`SharedServiceProvider`) and is allowed in `staging`. The log format defaults to JSON in both (ADR 0073). Per [ci.yml](../.github/workflows/ci.yml), `main` builds the staging image (`build-staging`); nothing deploys it, and no `production` build job exists.

A reasonable split, not a measured one: separate AWS accounts or at least separate VPCs, databases, brokers and secret stores per environment, one task definition family per environment, and the same image digest promoted from staging to production.

## Not done, and open questions

- **Authentication of the public API.** The read API is public by decision (ADR 0037); the chat has no accounts and its only credential is the conversation id (ADR 0057). Exposing this to the internet without authentication, a WAF or per-client limits is a decision that was not made. The rate limits are per address.
- **TLS and real client IPs.** TLS would end at the ALB (certificate management **(to be checked)**). The trusted-proxy setup (private ranges, nginx overwriting `X-Forwarded-For`) assumes nginx is the edge; behind an ALB it is not. Either nginx takes the client address from the ALB's header with a list of trusted ALB addresses, or the ALB talks to the application directly and the proxy settings change. Not designed.
- **Whether nginx stays as a container in the task.** ADR 0019 puts nginx in front of every runtime; behind an ALB it may be redundant. Not decided.
- **The `app` host name inside a task** (see the components table).
- **RabbitMQ over TLS** and the Amazon MQ version (above), or the move to SQS and SNS, which is a new `EventBus` implementation, a new consumer and new retry and dead-letter handling, not configuration.
- **A real model, embedder, translator and mail transport.** All are stubs or mocks today (README, "What is real and what is a stand-in"); a deployment before that serves a demonstration. Outbound network access, key handling and cost limits for the real ones are not designed.
- **Infrastructure as code** is not written. No Terraform, CloudFormation or CDK exists in the repository.
- **A build and push job** for the production image, and a deploy job: not written. CI cannot reach AWS today.
- **Cost estimates** were not made: no sizes, no counts, no prices.
- **Capacity.** The measured numbers (docs/vector-search.md, docs/db-performance.md) are one machine with 20000 to 200000 synthetic rows; none says how many tasks or what database size a real load needs.
- **Backup, restore and disaster recovery**, including re-embedding after a restore, were not designed.
- **Zero-downtime migrations** for changes that are not additive: no policy.
- **The pipeline that keeps the task definitions' non-secret environment equal to the committed environment files.**
