<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Finance\FinanceCheck;
use App\Domain\Shared\BusinessDate;
use App\Monitoring\AlertKind;
use App\Monitoring\Alerts;
use App\Telegram\Group\TeamMessages;
use App\Telegram\Screens\Message;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('app:check-finances')]
#[Description('Check that all recorded money adds up. It changes nothing.')]
class CheckFinances extends Command
{
    public function handle(FinanceCheck $check): int
    {
        $problems = $check->problems();
        rescue(fn () => app(Alerts::class)->report(AlertKind::Finance, $problems !== [], count($problems)));
        if ($problems === []) {
            $this->info('No problems found');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }
        Log::critical('The finance check found problems.', ['problems' => $problems]);
        // Without details: they are in the log. Once a day, however often the check runs.
        rescue(fn () => app(TeamMessages::class)->post(fn () => new Message(
            '⚠️ '.__('The nightly check found figures that do not add up (:count). Nothing was changed. Tell whoever looks after the system.', ['count' => count($problems)]),
        ), 'finance-check:'.BusinessDate::today()->toDateString()));

        return self::FAILURE;
    }
}
