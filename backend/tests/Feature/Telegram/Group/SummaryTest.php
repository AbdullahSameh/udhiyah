<?php

declare(strict_types=1);

use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupService;
use App\Telegram\Transport\OutboxMessage;

beforeEach(function () {
    fakeTelegram();
    $this->travelTo('2026-12-27 08:00:00'); // 10:00 in Cairo
    $this->season = currentSeason();
    account();
    $this->sameh = linkedUser();
    $this->sister = linkedUser();
    $this->sameh->update(['name' => 'سامح']);
    $this->sister->update(['name' => 'منى']);
    $this->c = customer();
    $this->travel(1)->minutes();
    teamGroup($this->sameh, $this->sister);
    $this->travel(1)->minutes();
});

/** @return list<string> */
function summaries(): array
{
    return OutboxMessage::where('dedupe_key', 'like', 'summary:%')->orderBy('id')->get()->map(fn ($m) => preg_replace('/[\x{2066}-\x{2069}\x{200E}\x{200F}]/u', '', $m->payload['text']))->all();
}

it('sums up the day at 22:00 once', function () {
    separately(fn () => payAs($this->sameh, $this->c, '1,000'));
    separately(fn () => payAs($this->sister, $this->c, '500', '2026-12-20'));
    separately(fn () => reservation($this->season, $this->c));
    saysInGroup($this->sameh, 'أحمد دفع');
    $this->travelTo('2026-12-27 19:59:00');
    announce();
    expect(summaries())->toBe([]);
    $this->travelTo('2026-12-27 20:00:00');
    announce();
    announce();
    expect(summaries())->toHaveCount(1)->and(summaries()[0])->toContain('2026-12-27')->toContain('1,500 ج.م')->toContain('سامح 1')->toContain('منى 1')->toContain('حجوزات جديدة: 1')
        ->toContain('بتاريخ سابق: 1')->toContain('العمليات المعلقة: 1')->not->toContain('0111');
});

it('sends one a day, also when it was down at the hour or the hour was changed', function () {
    $this->travelTo('2026-12-27 21:30:00');
    announce();
    app(TeamGroupService::class)->updateSettings(actor(), 'ar', '23:45', 4);
    $this->travelTo('2026-12-27 21:50:00');
    announce();
    expect(summaries())->toHaveCount(1);
    separately(fn () => payAs($this->sameh, $this->c, '70'));
    $this->travelTo('2026-12-30 21:50:00'); // down for two days
    announce();
    expect(summaries())->toHaveCount(2)->and(summaries()[1])->toContain('70 ج.م')->toContain('2026-12-27 23:29');
});

it('misses nothing between two summaries', function () {
    $this->travelTo('2026-12-27 20:00:00');
    separately(fn () => payAs($this->sameh, $this->c, '11')); // within the minute that is left for the next one
    announce();
    $this->travelTo('2026-12-28 20:00:00');
    announce();
    expect(summaries()[0])->toContain('لم تُسجل أي عملية')->and(summaries()[1])->toContain('11 ج.م');
});

it('says in one line that nothing was recorded', function () {
    $this->travelTo('2026-12-27 20:00:00');
    announce();
    expect(summaries())->toHaveCount(1)->and(substr_count(summaries()[0], "\n"))->toBe(0);
});

it('sends none on the evening the group is linked after the hour', function () {
    $this->travelTo('2026-12-27 20:30:00');
    app(TeamGroupService::class)->unlink(actor());
    teamGroup($this->sameh);
    $this->travel(5)->minutes();
    announce();
    expect(summaries())->toBe([]);
});

it('keeps the end of the period only when the message was written', function () {
    $this->travelTo('2026-12-27 20:00:00');
    announce();
    expect(TeamGroup::sole()->last_summary_at->toDateTimeString())->toBe('2026-12-27 19:59:00');
});
