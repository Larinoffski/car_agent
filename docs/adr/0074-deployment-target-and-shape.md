# 0074. Deployment target and shape

## Status

Proposed

## Date

2026-11-30

## Context

The repository builds a deployable image per runtime (`fpm-prod`, `frankenphp-prod`, ADR 0018) and validates the `staging` and `production` compose overlays, which hold only the `app` service: the platform brings the database, the broker, the cache and the secrets (ADR 0013, ADR 0034). No deployment exists and none is made here. A target has to be named so that the first one is not decided under pressure, and so that the signals the application already produces (parked outbox events, dead-letter queue depth, `llm_calls`, 5xx) have a place to go.

## Decision

Proposed, to be accepted when a first deployment is made: AWS, with the application as containers on ECS Fargate, one service per process type (web, scheduler, consumer, and optionally a long-running outbox relay), RDS for PostgreSQL with pgvector, Amazon MQ for RabbitMQ, Secrets Manager or SSM Parameter Store for the keys of `envs/secrets.env.example`, and CloudWatch for the JSON logs (ADR 0073) and alarms. Migrations run as a one-off task before the service update. The shape and its open questions are in [docs/deployment-aws.md](../deployment-aws.md), which is a design: none of its AWS statements has been verified against AWS.

## Alternatives considered

- One virtual machine running the compose stack: the least to build, no managed database or broker, and the single machine is the single point of failure. Acceptable for a demonstration, not what `production` is for.
- Kubernetes: more moving parts than the process types here justify; nothing in the repository needs it.
- SQS and SNS instead of RabbitMQ: removes the broker to operate, but the consumer's retry queue, dead-letter queue and `replay-dlq` are written for RabbitMQ (ADR 0069) and the `EventBus` contract has one real implementation; the swap is possible (ADR 0032) and would be a new implementation, not a configuration change.

## Consequences

Nothing changes in the code or in CI. Accepting this ADR starts work that does not exist yet: infrastructure as code, a build and push job for the production image, the `scheduler` and `consumer` task definitions, the pgvector availability check on the chosen RDS version, and the decisions listed as open in the design document.
