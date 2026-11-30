<?php

namespace App\Shared\Events\Console;

/** For a command that talks to the broker: under any other driver there is nothing for it to do, and it says so. */
trait RequiresRabbitMq
{
    private function brokerConfigured(): bool
    {
        $driver = config()->string('eventbus.driver');
        if ($driver === 'rabbitmq') {
            return true;
        }

        $this->error("EVENT_BUS_DRIVER={$driver}: there is no broker, so there is nothing to do. Set EVENT_BUS_DRIVER=rabbitmq and start the broker (make up COMPOSE_PROFILES=rabbitmq).");

        return false;
    }
}
