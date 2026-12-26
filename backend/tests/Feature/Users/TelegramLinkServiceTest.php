<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Users\Exceptions\LinkCodeInvalid;
use App\Domain\Users\Exceptions\TelegramAccountTaken;
use App\Domain\Users\TelegramLink;
use App\Domain\Users\TelegramLinkCode;
use App\Domain\Users\TelegramLinkService;
use App\Domain\Users\UserService;

function links(): TelegramLinkService
{
    return app(TelegramLinkService::class);
}

it('links with a code once and only for 15 minutes (A-34)', function () {
    $u = user();
    $code = links()->issueCode(actor(), $u);
    expect($code)->toMatch('/^[2-9A-HJKMNP-Z]{8}$/')
        ->and(TelegramLinkCode::sole()->code_hash)->toBe(hash('sha256', $code));

    $link = links()->link(' '.strtolower($code), 1001, 'Sameh');
    expect($link)->user_id->toBe($u->id)->telegram_user_id->toBe(1001)->telegram_name->toBe('Sameh')
        ->and(links()->userFor(1001)?->id)->toBe($u->id)
        ->and(fn () => links()->link($code, 1002, null))->toThrow(LinkCodeInvalid::class)
        ->and(fn () => links()->link('AAAAAAAA', 1002, null))->toThrow(LinkCodeInvalid::class)
        ->and(AuditLog::where('action', 'telegram.linked')->sole()->actor_user_id)->toBe($u->id);

    $late = links()->issueCode(actor(), user());
    $this->travel(16)->minutes();
    expect(fn () => links()->link($late, 1002, null))->toThrow(LinkCodeInvalid::class);
});

it('replaces the old code with a new one', function () {
    $u = user();
    $old = links()->issueCode(actor(), $u);
    $new = links()->issueCode(actor(), $u);
    expect(fn () => links()->link($old, 1001, null))->toThrow(LinkCodeInvalid::class)
        ->and(links()->link($new, 1001, null)->user_id)->toBe($u->id);
});

it('keeps one Telegram account per user and one user per account', function () {
    [$a, $b] = [user(), user()];
    links()->link(links()->issueCode(actor(), $a), 1001, null);

    expect(fn () => links()->link(links()->issueCode(actor(), $b), 1001, null))->toThrow(TelegramAccountTaken::class)
        ->and(fn () => links()->link(links()->issueCode(actor(), $a), 1002, null))->toThrow(TelegramAccountTaken::class);

    links()->unlink(actor(), $a);
    links()->unlink(actor(), $a);
    expect(links()->userFor(1001))->toBeNull()
        ->and(links()->link(links()->issueCode(actor(), $a), 1002, null)->telegram_user_id)->toBe(1002)
        ->and(TelegramLink::count())->toBe(1)
        ->and(AuditLog::where('action', 'telegram.unlinked')->count())->toBe(1);
});

it('knows no inactive user, and links none', function () {
    $u = user();
    $code = links()->issueCode(actor(), $u);
    links()->link($code, 1001, null);
    app(UserService::class)->setActive(actor(), $u, false);
    expect(links()->userFor(1001))->toBeNull();

    $other = user();
    $code = links()->issueCode(actor(), $other);
    app(UserService::class)->setActive(actor(), $other, false);
    expect(fn () => links()->link($code, 1002, null))->toThrow(LinkCodeInvalid::class);
});
