<?php

declare(strict_types=1);

use App\Domain\Shared\Channel;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

it('lets any active user act and refuses a deactivated one (D-30)', function () {
    actor()->assertActive();
    expect(actor()->channel)->toBe(Channel::Panel)
        ->and(fn () => actor(User::factory()->inactive()->create())->assertActive())->toThrow(AuthorizationException::class);
});
