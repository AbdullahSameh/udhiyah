<?php

declare(strict_types=1);

namespace App\Providers;

use App\Telegram\Conversation\DraftMemory;
use App\Telegram\Conversation\Sessions;
use App\Telegram\Transport\TelegramClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TelegramClient::class); // it keeps its connection open
        $this->app->bind(DraftMemory::class, Sessions::class); // the team group makes its dialog with its own
    }

    public function boot(): void
    {
        DB::prohibitDestructiveCommands($this->app->isProduction());
    }
}
