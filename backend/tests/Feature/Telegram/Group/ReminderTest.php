<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Shared\ActorContext;
use App\Domain\Team\TeamGroupService;

beforeEach(function () {
    fakeTelegram();
    $this->travelTo('2026-12-27 12:00:00'); // 14:00 in Cairo
    currentSeason();
    account();
    $this->sameh = linkedUser();
    $this->sameh->update(['name' => 'سامح']);
    $this->travel(1)->minutes();
    teamGroup($this->sameh);
});

it('reminds once of an operation left for four hours, without a phone number', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع');
    $draft = OperationDraft::sole();
    draft(DraftType::Transfer, actor: ActorContext::telegram($this->sameh)); // opened by mistake and empty
    $before = sentToGroup()->count();
    $this->travel(239)->minutes();
    announce();
    expect(sentToGroup()->count())->toBe($before);
    $this->travel(2)->minutes();
    announce();
    announce();
    $this->travel(1)->hours();
    announce();

    expect(sentToGroup()->count())->toBe($before + 1)->and(groupText())->toContain($draft->reference)->toContain('أحمد محمد')->toContain('سامح')->not->toContain('01112345678')
        ->and(substr_count(groupText(), '•'))->toBe(1)->and(array_values(groupButtons()))->toBe(['https://t.me/udhiyah_test_bot?start=pending']);
});

it('reminds of an unclear message nobody finished, after the hours of the settings', function () {
    app(TeamGroupService::class)->updateSettings(actor(), 'ar', '22:00', 1);
    saysInGroup($this->sameh, 'أحمد دفع');
    $this->travel(61)->minutes();
    announce();
    expect(groupText())->toContain(OperationDraft::sole()->reference);
});

it('does not remind at night', function (string $utc, bool $isTold) {
    app(TeamGroupService::class)->updateSettings(actor(), 'ar', '23:59', 1);
    saysInGroup($this->sameh, 'أحمد دفع');
    announce(); // the notice of the changed settings
    $before = sentToGroup()->count();
    $this->travelTo($utc);
    announce();
    expect(sentToGroup()->count() - $before)->toBe($isTold ? 1 : 0);
})->with([['2026-12-27 19:59:00', true], ['2026-12-27 20:00:00', false], ['2026-12-28 06:59:00', false], ['2026-12-28 07:00:00', true]]);

it('names ten at most in one message', function () {
    foreach (range(1, 12) as $i) {
        draft(null, text: "عميل {$i} دفع");
    }
    $this->travel(5)->hours();
    announce();
    $before = sentToGroup()->count();
    announce();
    expect(substr_count(groupText(), '•'))->toBe(10)->and(groupText())->toContain('2')->and(sentToGroup()->count())->toBe($before);
});
