<?php

declare(strict_types=1);

use App\Models\User;

it('lets every active user in, and nobody else (AC-32, AC-54)', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->actingAs(user())->get('/admin')->assertOk();
    $this->actingAs(User::factory()->inactive()->create())->get('/admin')->assertForbidden();
});

it('loads nothing from outside, so no user data leaves the system', function () {
    $user = User::factory()->create(['name' => '<أحمد> & Co']);
    $html = $this->actingAs($user)->get('/admin')->getContent();
    preg_match_all('~(?:src|href|action)="https?://([^/":]+)~', $html, $m);

    expect(array_values(array_diff(array_unique($m[1]), ['localhost', '127.0.0.1'])))->toBe([])
        ->and($html)->toContain('src="data:image/svg+xml;base64,');
});
