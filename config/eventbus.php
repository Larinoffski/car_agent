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
    ],

];
