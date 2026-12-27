<?php

namespace App\CsBot;

use App\CsBot\Console\KnowledgeCommand;
use App\CsBot\Console\PollCommand;
use App\CsBot\Desk\DeskController;
use App\CsBot\Desk\DeskToken;
use App\CsBot\Tebar\McpTebarClient;
use App\CsBot\Tebar\TebarClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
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

        // The API Sokasistem's server calls. One token, no browser ever talks to it.
        Route::prefix('api/csbot/v1')->middleware(['api', 'throttle:240,1', DeskToken::class])->group(function () {
            Route::get('settings', [DeskController::class, 'settings']);
            Route::patch('settings', [DeskController::class, 'updateSettings']);
            Route::put('settings/ai-key', [DeskController::class, 'updateAiKey'])->middleware('throttle:10,1');
            Route::get('branches', [DeskController::class, 'branches']);
            Route::patch('branches/{slug}', [DeskController::class, 'updateBranch']);
            Route::put('branches/{slug}/knowledge', [DeskController::class, 'knowledge']);
            Route::put('branches/{slug}/catalog', [DeskController::class, 'catalog']);
            Route::get('branches/{slug}/posts', [DeskController::class, 'posts']);
            // Each draft and each try-out is a paid model call, so these are throttled apart from the rest.
            Route::middleware('throttle:20,1')->group(function () {
                Route::post('branches/{slug}/knowledge/draft', [DeskController::class, 'draftKnowledge']);
                Route::post('drafts/items', [DeskController::class, 'draftItems']);
                Route::post('test', [DeskController::class, 'test']);
            });
            Route::get('inbound', [DeskController::class, 'inbox']);
            Route::get('inbound/{id}', [DeskController::class, 'show'])->whereNumber('id');
            Route::post('inbound/{id}/reply', [DeskController::class, 'reply'])->whereNumber('id');
            Route::post('inbound/{id}/resolve', [DeskController::class, 'resolve'])->whereNumber('id');
        });

        // Tebar has no verified webhook yet, so polling is how messages arrive.
        // The command does nothing while the bot is switched off or has no key.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('csbot:poll')->everyTwoMinutes()->withoutOverlapping();
        });
    }
}
