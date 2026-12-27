<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Monitoring\DatabaseRole;
use App\Telegram\Transport\Webhook;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Storage;
use Throwable;

#[Signature('app:preflight')]
#[Description('Check the settings of a production server. It changes nothing and shows no secret.')]
class Preflight extends Command
{
    public function handle(DatabaseRole $role): int
    {
        $isOk = true;
        foreach ($this->checks($role) as $what => $check) {
            try {
                $passes = $check();
            } catch (Throwable) {
                $passes = false;
            }
            $passes ? $this->line("ok     {$what}") : $this->error("WRONG  {$what}");
            $isOk = $isOk && $passes;
        }

        return $isOk ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, Closure(): bool> */
    private function checks(DatabaseRole $role): array
    {
        return [
            'The environment is production' => fn () => config('app.env') === 'production',
            'Debug mode is off' => fn () => config('app.debug') === false,
            'APP_URL starts with https' => fn () => Webhook::hasHttps(),
            'APP_KEY is set' => fn () => (string) config('app.key') !== '',
            'Cookies are sent over https only' => fn () => config('session.secure') === true,
            'Sessions are encrypted' => fn () => config('session.encrypt') === true,
            'The proxy is trusted' => fn () => (string) config('trustedproxy.proxies') !== '',
            'The bot has a token and a name' => fn () => config()->string('telegram.token') !== '' && config()->string('telegram.username') !== '',
            'The webhook path and secret are long enough' => fn () => Webhook::hasLongSecrets(),
            'The database role can only read and write rows' => fn () => $role->isLimited(),
            'No migration is waiting' => fn () => $this->waitingMigrations() === [],
            'Receipts can be stored' => fn () => $this->canStoreReceipts(),
            'There is an active user' => fn () => User::query()->where('is_active', true)->exists(),
        ];
    }

    /** @return list<string> */
    private function waitingMigrations(): array
    {
        $migrator = app('migrator');
        assert($migrator instanceof Migrator);

        return array_values(array_diff(
            array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()])),
            $migrator->getRepository()->getRan(),
        ));
    }

    private function canStoreReceipts(): bool
    {
        $disk = Storage::disk('receipts');
        $disk->put('.preflight', 'ok');

        try {
            return $disk->get('.preflight') === 'ok';
        } finally {
            $disk->delete('.preflight');
        }
    }
}
