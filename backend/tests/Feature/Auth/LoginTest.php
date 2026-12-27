<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Auth\Pages\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

$login = fn (string $email, string $password) => Livewire::test(Login::class)
    ->fillForm(['email' => $email, 'password' => $password])->call('authenticate');

it('signs an active user in with a password', function () use ($login) {
    $user = User::factory()->create(['password' => 'correct-horse-battery']);
    $login($user->email, 'correct-horse-battery')->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($user);
});

it('refuses a wrong password and a deactivated user (AC-32)', function () use ($login) {
    $active = User::factory()->create(['password' => 'correct-horse-battery']);
    $inactive = User::factory()->inactive()->create(['password' => 'correct-horse-battery']);
    $login($active->email, 'wrong-horse-battery')->assertHasFormErrors(['email']);
    $login($inactive->email, 'correct-horse-battery')->assertHasFormErrors(['email']);
    $this->assertGuest();
});

it('opens the panel from the home page', fn () => $this->get('/')->assertRedirect('/admin'));

it('sees the own address of each visitor', function () {
    config(['trustedproxy.proxies' => '*']);
    Route::get('/_ip', fn (Request $request) => [$request->ip(), $request->isSecure()]);

    foreach (['203.0.113.7', '203.0.113.8'] as $ip) {
        $this->withHeaders(['X-Forwarded-For' => $ip, 'X-Forwarded-Proto' => 'https'])->get('/_ip')->assertExactJson([$ip, true]);
    }
});

it('blocks only the address that keeps failing (AC-75)', function () {
    $user = User::factory()->create(['password' => 'correct-horse-battery']);
    $from = function (string $ip, string $password) use ($user) {
        $page = Livewire::test(Login::class);
        // Livewire's own test requests carry no address.
        app()->rebinding('request', fn ($app, Request $request) => $request->server->set('REMOTE_ADDR', $ip));

        return $page->fillForm(['email' => $user->email, 'password' => $password])->call('authenticate');
    };
    for ($i = 0; $i < 5; $i++) {
        $from('203.0.113.7', 'wrong-horse-battery');
    }
    $from('203.0.113.7', 'correct-horse-battery');
    $this->assertGuest();
    $from('203.0.113.8', 'correct-horse-battery');
    $this->assertAuthenticatedAs($user);
});

it('believes no forwarded address unless told to', function () {
    Route::get('/_ip', fn (Request $request) => [$request->ip()]);
    $this->withHeaders(['X-Forwarded-For' => '203.0.113.7'])->get('/_ip')->assertExactJson(['127.0.0.1']);
});
