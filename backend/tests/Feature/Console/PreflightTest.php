<?php

declare(strict_types=1);

use App\Models\User;
use App\Monitoring\DatabaseRole;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('receipts');
    config([
        'app.env' => 'production', 'app.debug' => false, 'app.url' => 'https://panel.example.com',
        'session.secure' => true, 'session.encrypt' => true, 'trustedproxy.proxies' => '*',
        'telegram.webhook_path' => str_repeat('p', 40), 'telegram.webhook_secret' => str_repeat('s', 40),
    ]);
    // The role of the tests is a superuser.
    $this->mock(DatabaseRole::class)->shouldReceive('isLimited')->andReturnTrue()->byDefault();
    user();
});

it('passes with production settings and shows no secret', function () {
    expect(Artisan::call('app:preflight'))->toBe(0);
    expect(Artisan::output())->toContain('ok     No migration is waiting')->not->toContain(str_repeat('p', 40))->not->toContain(str_repeat('s', 40))
        ->not->toContain(config('telegram.token'))->not->toContain(config('app.key'))
        ->and(Storage::disk('receipts')->allFiles())->toBe([]);
});

it('names each wrong setting (AC-74)', function (Closure $break, string $line) {
    $break();
    expect(Artisan::call('app:preflight'))->toBe(1);
    $output = Artisan::output(); // it can be read once
    expect($output)->toContain("WRONG  {$line}")->and(mb_substr_count($output, 'WRONG'))->toBe(1);
})->with([
    [fn () => config(['app.env' => 'local']), 'The environment is production'],
    [fn () => config(['app.debug' => true]), 'Debug mode is off'],
    [fn () => config(['app.url' => 'http://panel.example.com']), 'APP_URL starts with https'],
    [fn () => config(['session.secure' => false]), 'Cookies are sent over https only'],
    [fn () => config(['session.encrypt' => false]), 'Sessions are encrypted'],
    [fn () => config(['app.key' => '']), 'APP_KEY is set'],
    [fn () => config(['telegram.token' => '']), 'The bot has a token and a name'],
    [fn () => config(['telegram.username' => '']), 'The bot has a token and a name'],
    [fn () => config(['telegram.webhook_path' => 'short']), 'The webhook path and secret are long enough'],
    [fn () => config(['telegram.webhook_secret' => 'short']), 'The webhook path and secret are long enough'],
    [fn () => config(['trustedproxy.proxies' => null]), 'The proxy is trusted'],
    [fn () => app(DatabaseRole::class)->shouldReceive('isLimited')->andReturnFalse(), 'The database role can only read and write rows'],
    [fn () => DB::table('migrations')->where('migration', 'like', '%create_draft_reminders')->delete(), 'No migration is waiting'],
    [fn () => config(['filesystems.disks.receipts.root' => '/proc/nowhere']) ?: Storage::forgetDisk('receipts'), 'Receipts can be stored'],
    [fn () => User::query()->update(['is_active' => false]), 'There is an active user'],
]);

it('sees that the role of the tests can do too much', fn () => expect((new DatabaseRole)->isLimited())->toBeFalse());

it('knows a role that can only read and write rows', function () {
    DB::unprepared('CREATE ROLE preflight_test; REVOKE CREATE ON SCHEMA public FROM PUBLIC; GRANT USAGE ON SCHEMA public TO preflight_test;
        GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO preflight_test');
    $isLimited = function (): bool {
        DB::statement('SET LOCAL ROLE preflight_test');

        return tap((new DatabaseRole)->isLimited(), fn () => DB::statement('RESET ROLE'));
    };
    expect($isLimited())->toBeTrue();
    DB::statement('GRANT TRUNCATE ON users TO preflight_test');
    expect($isLimited())->toBeFalse();
});
