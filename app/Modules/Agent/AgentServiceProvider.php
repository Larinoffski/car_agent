<?php

namespace App\Modules\Agent;

use App\Modules\Agent\Tools\ToolOutput;
use Illuminate\Support\ServiceProvider;

class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Not a singleton: the caps are read from config on every resolution, and the class holds no state.
        $this->app->bind(ToolOutput::class, fn (): ToolOutput => new ToolOutput(
            config()->integer('agent.tools.max_field_chars'),
            config()->integer('agent.tools.max_result_bytes'),
        ));
    }
}
