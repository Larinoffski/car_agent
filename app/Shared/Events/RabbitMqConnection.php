<?php

namespace App\Shared\Events;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;

/** Opens a channel to the broker of `config/eventbus.php`. One per process that talks to the broker; it holds no state. */
class RabbitMqConnection
{
    public function channel(): AMQPChannel
    {
        $connection = new AMQPStreamConnection(
            config()->string('eventbus.rabbitmq.host'),
            config()->integer('eventbus.rabbitmq.port'),
            config()->string('eventbus.rabbitmq.user'),
            config()->string('eventbus.rabbitmq.password'),
            config()->string('eventbus.rabbitmq.vhost'),
            connection_timeout: (float) config()->integer('eventbus.rabbitmq.connect_timeout'),
            read_write_timeout: (float) config()->integer('eventbus.rabbitmq.read_write_timeout'),
            heartbeat: config()->integer('eventbus.rabbitmq.heartbeat'),
            channel_rpc_timeout: (float) config()->integer('eventbus.rabbitmq.read_write_timeout'),
        );

        return $connection->channel();
    }
}
