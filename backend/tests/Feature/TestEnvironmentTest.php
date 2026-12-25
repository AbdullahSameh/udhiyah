<?php

declare(strict_types=1);
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('runs on the isolated postgres test database', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('udhiyah_test');
});

it('blocks stray HTTP requests', function () {
    expect(fn () => Http::get('https://example.com'))->toThrow(RuntimeException::class);
});

it('talks to the database in UTC', function () {
    expect(DB::selectOne('show timezone')->TimeZone)->toBe('UTC');
});

it('accepts files the size of a phone photo (Review Focus 4)', function () {
    expect(ini_get('upload_max_filesize'))->toBe('12M')->and(ini_get('post_max_size'))->toBe('14M');
});

it('forbids destructive database commands in production', function () {
    app()->detectEnvironment(fn () => 'production');

    try {
        (new AppServiceProvider(app()))->boot();
        // The connection doesn't exist, so nothing could be dropped even if the command ran.
        $this->artisan('migrate:fresh', ['--database' => 'none', '--force' => true])->expectsOutputToContain('prohibited')->assertFailed();
    } finally {
        DB::prohibitDestructiveCommands(false);
    }
});
