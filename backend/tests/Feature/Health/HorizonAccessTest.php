<?php

declare(strict_types=1);

use App\Models\User;

it('shows Horizon to signed-in active users only', function () {
    $this->get('/horizon')->assertForbidden();
    $this->actingAs(user())->get('/horizon')->assertOk();
    $this->actingAs(User::factory()->inactive()->create())->get('/horizon')->assertForbidden();
});
