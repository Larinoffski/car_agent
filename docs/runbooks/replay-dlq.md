# Runbook: the dead-letter queue of the lead consumer

`leads.notify_dealer.dlq` holds messages the consumer could not handle: poison messages (malformed, unknown lead) and messages that failed 5 deliveries (a failing mail transport, a database error). The flow and the guarantees are in [../events.md](../events.md); the decision is ADR 0069. It runs only with `EVENT_BUS_DRIVER=rabbitmq`.

## When

- A message in the dead-letter queue (`rabbitmqctl list_queues name messages_ready` shows `leads.notify_dealer.dlq` above 0, or the management UI on 127.0.0.1:15673).
- The consumer logged `Event handling failed, giving up` or `Poison message moved to the dead-letter queue`.

Replay only after the cause is fixed: a message that fails again goes through the retries and returns to the queue.

Replay within the retention of `processed_events` (`EVENTS_RETENTION_DAYS`, 30 days, pruned daily by `events:prune`). The retention must exceed the longest time a message can sit in the retry path or the dead-letter queue before a replay: once the record of an event is pruned, a replayed message is no longer recognised as processed and is handled again (a lead already `sent` still gets no second mail, because of the status check). If the oldest message is near the limit, replay it first or raise the retention before the next prune.

## Inspect

The messages hold identifiers only (`lead_id`, `listing_id`, `dealer_id`), so they are safe to read. The `x-failure` header says why the message was dead-lettered (class and sanitised message); `x-death` shows how often it was rejected.

- Management UI: Queues, `leads.notify_dealer.dlq`, Get messages. Choose "Nack message requeueing true" so nothing is consumed.
- From the shell, without consuming (the container has the broker's user and password in its environment):

```sh
docker exec car_agent-app-1 sh -c 'curl -s -u "$RABBITMQ_USER:$RABBITMQ_PASSWORD" -H "content-type: application/json" \
  -X POST http://rabbitmq:15672/api/queues/%2F/leads.notify_dealer.dlq/get \
  -d "{\"count\":10,\"ackmode\":\"ack_requeue_true\",\"encoding\":\"auto\"}"'
```

- The consumer's log lines carry `event_id`; the database says what happened to the lead: `SELECT id, status FROM leads WHERE id = <lead_id>` and `SELECT * FROM processed_events WHERE event_id = '<event_id>'`.

## Replay

```sh
make replay-dlq                    # all messages that waited when it started
make replay-dlq ARGS="--limit=10"  # at most 10
```

Each message is copied to the work queue with a fresh history (the broker's `x-death` trail and the `x-failure` note are dropped, so it gets its 5 deliveries again), and acked in the dead-letter queue after the broker confirmed the copy. The consumer (`make consume`) must be running to process them; it exits when the connection is lost, so a supervisor must restart it.

If a republish fails (the broker does not confirm, the connection drops) the command stops, prints how many messages it moved and why it stopped (class only), and exits non-zero. The message that failed is still in the dead-letter queue; run the command again once the broker is healthy.

Parked events of the outbox (not of the broker) are a separate case: `outbox:retry-failed {--id=}` re-arms them.

## What is safe

- Running the command twice, or two at once: each takes different messages; a message copied twice is absorbed by the consumer, which records every event id and locks the lead. A lead that is already `sent` gets no second mail.
- A crash during the replay leaves a message in both queues, never in neither.
- Replaying a poison message: it goes back to the dead-letter queue on its first delivery. Do not loop; fix or discard it.
- The command refuses to create the queue: if it does not exist, run `make topology`.

## What is not

- Discarding: `rabbitmqctl purge_queue leads.notify_dealer.dlq` deletes the messages for good. The lead stays `new` in the database; if the event is still wanted, write a new `lead.created` row to `outbox_events` or mark the lead by hand.
- A lead whose event was purged is not retried by anything.
- Changing the retry delay: the broker refuses to redeclare `leads.notify_dealer.retry` with another ttl; delete the queue (it should be empty) and run `make topology`.
