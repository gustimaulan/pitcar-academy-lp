<?php

namespace App\CsBot;

use App\CsBot\Console\KnowledgeCommand;
use App\CsBot\Console\PollCommand;
use App\CsBot\Tebar\McpTebarClient;
use App\CsBot\Tebar\TebarClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Everything the CS bot adds to the application is registered here, so the
 * rest of the backend does not have to know the bot exists.
 */
class CsBotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TebarClient::class, McpTebarClient::class);
    }

    public function boot(): void
    {
        $this->commands([PollCommand::class, KnowledgeCommand::class]);

        // Tebar has no verified webhook yet, so polling is how messages arrive.
        // The command does nothing while the bot is switched off or has no key.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('csbot:poll')->everyTwoMinutes()->withoutOverlapping();
        });
    }
}
