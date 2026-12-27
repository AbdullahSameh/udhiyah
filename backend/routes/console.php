<?php

declare(strict_types=1);

use App\Telegram\Group\AnnounceOperations;
use Illuminate\Support\Facades\Schedule;

Schedule::command('app:heartbeat')->everyMinute();
Schedule::command('telegram:sweep')->everyMinute();
Schedule::command('telegram:check-group')->everyFiveMinutes();
Schedule::job(new AnnounceOperations)->everyTenSeconds();
Schedule::command('app:check-finances')->dailyAt('03:00')->timezone(config()->string('app.display_timezone'));
