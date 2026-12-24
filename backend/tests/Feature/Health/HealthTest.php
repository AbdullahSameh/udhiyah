<?php

declare(strict_types=1);
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;

it('reports core health and a fresh scheduler heartbeat', function () {
    $this->artisan('app:heartbeat')->assertSuccessful();
    $this->getJson('/health/core')->assertOk()->assertExactJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok', 'scheduler' => 'ok']]);
});
it('is degraded, not down, when the heartbeat is stale', function () {
    $this->artisan('app:heartbeat');
    $this->travel(6)->minutes();
    $this->getJson('/health/core')->assertOk()->assertJsonPath('status', 'degraded')->assertJsonPath('checks.scheduler', 'stale');
});
it('reports AI separately from core', fn () => $this->getJson('/health/ai')->assertOk()->assertExactJson(['status' => 'disabled']));

it('is degraded when the scheduler never ran or Redis is down', function () {
    Redis::shouldReceive('connection')->with('health')->andThrow(new RedisException('gone'));
    $this->getJson('/health/core')->assertOk()
        ->assertExactJson(['status' => 'degraded', 'checks' => ['database' => 'ok', 'redis' => 'down', 'scheduler' => 'stale']]);
});
it('is down with 503 when the database is down', function () {
    DB::shouldReceive('select')->andThrow(new PDOException('gone'));
    $this->getJson('/health/core')->assertStatus(503)
        ->assertExactJson(['status' => 'down', 'checks' => ['database' => 'down', 'redis' => 'ok', 'scheduler' => 'unknown']]);
});
it('needs neither a session nor Redis to answer', function (string $uri) {
    $middleware = Route::gatherRouteMiddleware(Route::getRoutes()->match(request()->create($uri)));
    expect($middleware)->toBe([ThrottleRequests::class.':60,1'])->and(config('cache.limiter'))->not->toBeNull();
})->with(['/health/core', '/health/ai']);
it('schedules the heartbeat every minute', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'app:heartbeat'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *');
});
it('stays healthy while the last heartbeat is under 5 minutes old', function () {
    $this->artisan('app:heartbeat');
    $this->travel(4)->minutes();
    $this->getJson('/health/core')->assertJsonPath('checks.scheduler', 'ok');
});
it('gives up on a hanging Redis within seconds', function () {
    expect(config('database.redis.health'))->toMatchArray(['timeout' => 2, 'read_timeout' => 2, 'max_retries' => 0]);
});
