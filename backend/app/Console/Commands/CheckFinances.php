<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Finance\FinanceCheck;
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
        if ($problems === []) {
            $this->info('No problems found');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }
        Log::critical('The finance check found problems.', ['problems' => $problems]);

        return self::FAILURE;
    }
}
