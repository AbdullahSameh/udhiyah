<?php

declare(strict_types=1);

namespace App\Providers;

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
    }

    public function boot(): void
    {
        DB::prohibitDestructiveCommands($this->app->isProduction());
    }
}
