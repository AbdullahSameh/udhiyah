<?php

declare(strict_types=1);

use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupStatus;
use App\Models\User;

beforeEach(fn () => fakeTelegram());

/** Opens the page of a group from the menu. */
function opensGroup(User $u, CowGroup $g): void
{
    says($u, '/menu');
    taps($u, 'المجموعات');
    taps($u, $g->reference);
}

it('fills a group, replaces a member and assigns a cow (AC-05, AC-08)', function () {
    $u = linkedUser();
    $s = currentSeason();
    [$a, $b] = [reservation($s, customer(), '1/2'), reservation($s, customer('01012345678', 'محمود'), '1/2')];
    $c = reservation($s, customer('01212345678', 'سعيد'), '1/2');
    [$cow, $better] = [cow($o = farmOrder($s), '450'), cow($o, '500')];
    says($u, '/menu');
    taps($u, 'المجموعات');
    taps($u, 'مجموعة جديدة');
    taps($u, 'تأكيد');
    $g = CowGroup::sole();
    foreach ([$a, $b] as $r) {
        opensGroup($u, $g);
        taps($u, 'إضافة حجز إلى مجموعة');
        taps($u, $r->reference);
        taps($u, 'تأكيد');
    }
    expect(lastMessage($u))->toContain('أحمد محمد', 'محمود');
    opensGroup($u, $g);
    taps($u, 'استبدال مشترك');
    taps($u, 'محمود');
    taps($u, 'سعيد');
    says($u, 'تبديل');
    taps($u, 'تأكيد');
    expect(lastMessage($u))->toContain('سعيد')->not->toContain('محمود');
    opensGroup($u, $g);
    taps($u, 'تخصيص بقرة');
    taps($u, $cow->reference);
    taps($u, 'تأكيد');
    opensGroup($u, $g);
    taps($u, 'استبدال البقرة');
    taps($u, $better->reference);
    says($u, 'أفضل');
    taps($u, 'تأكيد');
    expect($g->fresh()->activeCow->id)->toBe($better->id)->and($g->activeMembers()->pluck('reservation_id')->sort()->values()->all())->toBe([$a->id, $c->id]);
});

it('says why when a share does not fit or an eighth member is added (AC-06)', function () {
    $u = linkedUser();
    $s = currentSeason();
    $g = group($s);
    addMembers($g, [reservation($s, customer(), '6/7')]);
    $r = reservation($s, customer('01012345678', 'محمود'), '1/2');
    opensGroup($u, $g);
    taps($u, 'إضافة حجز إلى مجموعة');
    taps($u, $r->reference);
    taps($u, 'تأكيد');
    expect(lastMessage($u))->toContain('1/7')->and($g->activeMembers()->count())->toBe(1);

    $full = group($s);
    foreach (range(1, 7) as $i) {
        addMembers($full, [reservation($s, customer("0121234567{$i}", "عميل {$i}"), '1/7')]);
    }
    opensGroup($u, $full);
    expect(implode(lastButtons($u)))->not->toContain('إضافة حجز');
});

it('moves and removes a member, takes the cow away, closes and reopens', function () {
    $u = linkedUser();
    $s = currentSeason();
    [$g, $other] = [group($s), group($s)];
    addMembers($g, [$r = reservation($s, customer())]);
    assignCow($g, cow(farmOrder($s)));
    opensGroup($u, $g);
    taps($u, 'نقل إلى مجموعة أخرى');
    taps($u, 'أحمد محمد');
    taps($u, $other->reference);
    says($u, 'طلب');
    taps($u, 'تأكيد');
    expect($r->fresh()->activeMembership->group_id)->toBe($other->id);
    opensGroup($u, $other);
    taps($u, 'إخراج من المجموعة');
    taps($u, 'أحمد محمد');
    says($u, 'خرج');
    taps($u, 'تأكيد');
    expect($r->fresh()->activeMembership)->toBeNull();
    opensGroup($u, $g);
    taps($u, 'إلغاء تخصيص البقرة');
    says($u, 'مرضت');
    taps($u, 'تأكيد');
    opensGroup($u, $g);
    taps($u, 'إغلاق المجموعة');
    says($u, 'انتهت');
    taps($u, 'تأكيد');
    expect($g->fresh())->status->toBe(GroupStatus::Closed)->activeCow->toBeNull();
    says($u, $g->reference);
    expect(implode(lastButtons($u)))->not->toContain('إضافة حجز', 'تخصيص');
    taps($u, 'إعادة فتح المجموعة');
    says($u, 'تعديل');
    taps($u, 'تأكيد');
    expect($g->fresh()->status)->toBe(GroupStatus::Open);
});
