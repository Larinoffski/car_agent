<?php

return [

    /*
    | Domain event bus implementation (ADR 0022): log, rabbitmq.
    */
    'driver' => env('EVENT_BUS_DRIVER', 'log'),

    'rabbitmq' => [
        'host' => env('RABBITMQ_HOST', 'rabbitmq'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER', 'guest'),
        'password' => env('RABBITMQ_PASSWORD', 'guest'),
        'vhost' => env('RABBITMQ_VHOST', '/'),
        // Durable topic exchange; the routing key is the event name.
        'exchange' => env('RABBITMQ_EXCHANGE', 'domain_events'),
        // Seconds. read_write_timeout must be at least twice the heartbeat.
        'connect_timeout' => (int) env('RABBITMQ_CONNECT_TIMEOUT', 3),
        'read_write_timeout' => (int) env('RABBITMQ_READ_WRITE_TIMEOUT', 60),
        'heartbeat' => (int) env('RABBITMQ_HEARTBEAT', 30),
        // Longest wait for the broker to confirm a published event.
        'confirm_timeout' => (int) env('RABBITMQ_CONFIRM_TIMEOUT', 5),

        // The consumer of lead.created (ADR 0069): `leads:notify-dealer`. The retry queue and the dead-letter queue are
        // named after the work queue: `<queue>.retry`, `<queue>.dlq`.
        'consumer' => [
            'queue' => env('RABBITMQ_CONSUMER_QUEUE', 'leads.notify_dealer'),
            'binding_key' => env('RABBITMQ_CONSUMER_BINDING_KEY', 'lead.created'),
            // Unacknowledged messages one consumer holds at most.
            'prefetch' => (int) env('RABBITMQ_CONSUMER_PREFETCH', 5),
            // Deliveries of one message before it goes to the dead-letter queue.
            'max_deliveries' => (int) env('RABBITMQ_CONSUMER_MAX_DELIVERIES', 5),
            // Seconds a rejected message waits in the retry queue: the ttl of that queue. Changing it needs the queue to be deleted first.
            'retry_delay_seconds' => (int) env('RABBITMQ_CONSUMER_RETRY_DELAY_SECONDS', 30),
            // Longest wait for a message before the consumer looks at its stop flag.
            'wait_seconds' => (int) env('RABBITMQ_CONSUMER_WAIT_SECONDS', 1),
        ],
    ],

];
