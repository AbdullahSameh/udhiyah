<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Auth\Pages\Login;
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
