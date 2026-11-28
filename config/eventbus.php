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
    ],

];
