<?php

namespace App\Modules\Agent;

use App\Modules\Agent\Console\PurgeConversationsCommand;
use App\Modules\Agent\Loop\AgentSettings;
use App\Modules\Agent\Tools\CompareListingsTool;
use App\Modules\Agent\Tools\CreateDealerLeadTool;
use App\Modules\Agent\Tools\GetListingTool;
use App\Modules\Agent\Tools\SearchDocsTool;
use App\Modules\Agent\Tools\SearchListingsTool;
use App\Modules\Agent\Tools\ToolOutput;
use App\Modules\Agent\Tools\ToolRegistry;
use Illuminate\Contracts\Foundation\Application;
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

        // Not a singleton: the limits are read from config on every resolution. AgentLoop itself is autowired per
        // resolution too; it keeps no state between runs, and the LlmClient it gets is the scoped one (ADR 0033).
        $this->app->bind(AgentSettings::class, fn (): AgentSettings => AgentSettings::fromConfig());

        // The four read tools and the lead tool, which only proposes (ADR 0058). Not a singleton: each tool holds a ToolOutput with the caps of the moment.
        $this->app->bind(ToolRegistry::class, fn (Application $app): ToolRegistry => new ToolRegistry([
            $app->make(SearchListingsTool::class),
            $app->make(GetListingTool::class),
            $app->make(CompareListingsTool::class),
            $app->make(SearchDocsTool::class),
            $app->make(CreateDealerLeadTool::class),
        ]));
    }

    public function boot(): void
    {
        $this->commands([PurgeConversationsCommand::class]);
    }
}
