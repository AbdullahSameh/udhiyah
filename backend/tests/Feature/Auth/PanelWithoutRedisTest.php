<?php

declare(strict_types=1);

use App\Domain\Finance\FinancialTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Livewire\Livewire;

// A failing cache must never turn a saved change into an error page: people would enter it again.
beforeEach(function () {
    config(['cache.default' => 'redis', 'database.redis.cache.host' => '127.0.0.1', 'database.redis.cache.port' => 1, 'database.redis.cache.max_retries' => 0]);
    app()->forgetInstance('redis');
    app('cache')->purge('redis');
    expect(fn () => cache()->get('x'))->toThrow(RedisException::class);
});

it('answers panel updates', function () {
    $html = $this->actingAs(user())->get('/admin')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $m);

    $this->withHeader('X-Livewire', '1')->postJson(Livewire::getUpdateUri(), [
        'components' => [['snapshot' => html_entity_decode($m[1], ENT_QUOTES), 'updates' => [], 'calls' => []]],
    ])->assertOk();
});

it('still signs users in', function () {
    $user = User::factory()->create(['password' => 'correct-horse-battery']);
    Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'correct-horse-battery'])->call('authenticate')->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($user);
});

it('records a payment', function () {
    season();
    $this->actingAs(user());
    Livewire::test(ListTransactions::class)
        ->callAction('recordCustomerPayment', data: ['customer_id' => customer()->id, 'amount' => '5,000', 'account_id' => account()->id, 'method' => 'cash'])
        ->assertHasNoActionErrors()->assertNotified(__('Saved'));

    expect(FinancialTransaction::sole()->amount->piasters)->toBe(500_000);
});
