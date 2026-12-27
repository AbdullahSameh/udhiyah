<?php

declare(strict_types=1);

use App\Domain\Users\TelegramLinkCode;
use App\Domain\Users\TelegramLinkService;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\User;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Hash;

use function Pest\Livewire\livewire;

beforeEach(fn () => $this->actingAs($this->me = user()));

it('adds a user and refuses the same email and a short password', function () {
    $new = ['name' => 'محمود', 'email' => 'm@example.test', 'password' => 'first-password', 'locale' => 'en'];
    livewire(CreateUser::class)->fillForm([...$new, 'password' => '1234567'])->call('create')->assertHasFormErrors(['password']);
    livewire(CreateUser::class)->fillForm([...$new, 'password' => 'm@example.test'])->call('create')->assertHasFormErrors(['password']);
    livewire(CreateUser::class)->fillForm($new)->call('create')->assertHasNoFormErrors();
    livewire(CreateUser::class)->fillForm($new)->call('create')->assertHasFormErrors(['email']);

    expect(User::firstWhere('email', 'm@example.test'))->name->toBe('محمود')->locale->toBe('en');
    livewire(ListUsers::class)->assertSee(['محمود', 'm@example.test']);
});

it('edits, sets a password and deactivates another user, but not oneself', function () {
    $other = user();
    livewire(ViewUser::class, ['record' => $other->id])
        ->callAction('editDetails', data: ['name' => 'علي', 'email' => 'ali@example.test'])->assertHasNoActionErrors()->assertSee('علي')
        ->callAction('setPassword', data: ['password' => 'ali@example.test'])->assertHasActionErrors(['password']);
    livewire(ViewUser::class, ['record' => $other->id])
        ->callAction('setPassword', data: ['password' => 'new-password'])->assertHasNoActionErrors()
        ->callAction('deactivate')->assertHasNoActionErrors()->assertActionHidden('deactivate')->assertActionHidden('telegramCode')
        ->callAction('activate')->assertActionVisible('deactivate');
    expect(Hash::check('new-password', $other->fresh()->password))->toBeTrue();

    livewire(ViewUser::class, ['record' => $this->me->id])->assertActionHidden('deactivate');
});

it('shows the code in the panel and never stores it in plain text', function () {
    $other = user();
    livewire(ViewUser::class, ['record' => $other->id])->callAction('telegramCode');
    app(NotificationMailbox::class)->flush();
    $shown = json_encode(app(NotificationMailbox::class)->pull(), JSON_UNESCAPED_SLASHES);
    $code = preg_match('/start=([2-9A-HJKMNP-Z]{8})/', $shown, $m) === 1 ? $m[1] : null;
    expect($code)->not->toBeNull()->and(TelegramLinkCode::sole()->code_hash)->toBe(hash('sha256', $code))
        ->and(json_encode(TelegramLinkCode::sole()->getAttributes()))->not->toContain($code);

    app(TelegramLinkService::class)->link($code, 1001, 'Sameh');
    livewire(ViewUser::class, ['record' => $other->id])->assertSee('Sameh')->assertActionHidden('telegramCode')
        ->callAction('unlinkTelegram')->assertActionVisible('telegramCode');
    expect($other->fresh()->telegramLink)->toBeNull();
});
