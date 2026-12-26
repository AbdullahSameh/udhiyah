<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Drafts\HasImpact;
use App\Domain\Drafts\OperationRegistry;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Groups\Exceptions\GroupCapacityExceeded;
use App\Domain\Seasons\SeasonService;
use App\Presentation\ImpactLines;
use App\Support\Exceptions\InvalidValue;

it('asks for a reason only when a value is corrected or cleared (A-13, AC-44)', function () {
    $needsReason = function (DraftType $type, array $answers): bool {
        $d = draft($type, $answers);

        return in_array('reason', array_map(fn (DraftField $f) => $f->name, app(DraftService::class)->missing($d)), true);
    };
    $s = season();
    $c = cow(farmOrder($s));
    expect($needsReason(DraftType::SellingPrice, ['price' => 20_000]))->toBeFalse()
        ->and($needsReason(DraftType::SlaughterFee, ['fee' => 0]))->toBeFalse()
        ->and($needsReason(DraftType::CowWeight, ['cow' => $c->id, 'weight' => '450']))->toBeFalse()
        ->and($needsReason(DraftType::CowTag, ['cow' => $c->id, 'tag' => 'A']))->toBeFalse()
        ->and($needsReason(DraftType::FarmPrice, ['farm' => $c->farm_id, 'price' => 100]))->toBeFalse();

    post(draft(DraftType::SellingPrice, ['price' => 20_000]));
    post(draft(DraftType::SlaughterFee, ['fee' => 0]));
    farmPrice($s, $c->farm, '197');
    $tagged = cow($c->order, '400', 'B');
    expect($needsReason(DraftType::SellingPrice, ['price' => 21_000]))->toBeTrue()
        ->and($needsReason(DraftType::SellingPrice, ['price' => ['clear' => true]]))->toBeTrue()
        ->and($needsReason(DraftType::SlaughterFee, ['fee' => 500_000]))->toBeTrue()
        ->and($needsReason(DraftType::FarmPrice, ['farm' => $c->farm_id, 'price' => ['clear' => true]]))->toBeTrue()
        ->and($needsReason(DraftType::CowWeight, ['cow' => $tagged->id, 'weight' => ['clear' => true]]))->toBeTrue()
        ->and($needsReason(DraftType::CowTag, ['cow' => $tagged->id, 'tag' => 'C']))->toBeTrue();
});

it('clears a value only when there is one', function () {
    $s = season();
    expect(fn () => draft(DraftType::SellingPrice, ['price' => ['clear' => true]]))->toThrow(InvalidAnswer::class);
    post(draft(DraftType::SellingPrice, ['price' => 20_000]));
    post(draft(DraftType::SellingPrice, ['price' => ['clear' => true], 'reason' => 'خطأ']));
    expect($s->fresh()->selling_price_per_kg)->toBeNull();
});

it('refuses the price card when the price changed meanwhile (Review Focus 4)', function () {
    $s = season(priceEgp: '200');
    $d = draft(DraftType::SellingPrice, ['season' => $s->id, 'price' => 21_000, 'reason' => 'خطأ']);
    app(SeasonService::class)->setSellingPrice(actor(), $s->fresh(), egp('205'), 'من اللوحة', $s->fresh()->version);
    expect(fn () => post($d))->toThrow(StaleDraft::class)->and($s->fresh()->selling_price_per_kg->piasters)->toBe(20_500);

    post(app(DraftService::class)->refresh(actor(), $d->fresh()));
    expect($s->fresh()->selling_price_per_kg->piasters)->toBe(21_000);
});

it('never reads an empty fee as 0 (D-25)', function () {
    $s = season();
    foreach (['', ' ', '-'] as $empty) {
        expect(fn () => draft(DraftType::SlaughterFee, ['fee' => $empty]))->toThrow(InvalidValue::class);
    }
    foreach (['0', '٠'] as $zero) {
        expect(draft(DraftType::SlaughterFee, ['fee' => $zero])->given()->money('fee')?->piasters)->toBe(0);
    }
    expect($s->fresh()->slaughter_fee_per_cow)->toBeNull();
});

it('previews 88,650 to 87,750 with 900 overpaid, and changes no payment (AC-53)', function () {
    $s = season();
    $o = farmOrder($s, 1, '197');
    cow($o, '450');
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);
    $d = draft(DraftType::FarmPrice, ['farm' => $o->farm_id, 'price' => 19_500, 'reason' => 'خطأ']);
    $operation = app(OperationRegistry::class)->for($d->type);
    assert($operation instanceof HasImpact);
    app()->setLocale('en');

    expect(implode("\n", ImpactLines::farm($operation->impact($d->given()))))->toContain('88,650', '87,750', 'overpaid 900 EGP');
    post($d);
    expect(balances()->farmOrder($o->fresh())->overpaid()?->piasters)->toBe(90_000)->and(FinancialTransaction::count())->toBe(1);
});

it('replaces a member in one step, or changes nothing when the new share does not fit', function () {
    $s = season();
    addMembers($g = group($s), [reservation($s, customer(), '1/2'), $out = reservation($s, customer('01012345678'), '1/2')]);
    $big = reservation($s, customer('01212345678'), '1');
    $member = $out->activeMembership()->sole();
    $d = draft(DraftType::GroupReplaceMember, ['group' => $g->id, 'member' => $member->id, 'reservation' => $big->id, 'reason' => 'x']);

    expect(fn () => post($d))->toThrow(GroupCapacityExceeded::class)->and($member->fresh()->ended_at)->toBeNull();
    $fits = reservation($s, customer('01512345678'), '1/4');
    post(app(DraftService::class)->answer(actor(), $d->fresh(), ['reservation' => $fits->id], $d->version));
    expect($g->activeMembers()->pluck('reservation_id')->all())->toContain($fits->id)->not->toContain($out->id);
});

it('asks for a reason only when a cow takes the place of another', function () {
    $s = season();
    $o = farmOrder($s);
    assignCow($g = group($s), cow($o));
    $new = cow($o);
    $d = draft(DraftType::GroupAssignCow, ['group' => $g->id, 'cow' => $new->id]);
    expect(array_map(fn ($f) => $f->name, app(DraftService::class)->missing($d)))->toBe(['reason']);
    post(app(DraftService::class)->answer(actor(), $d, ['reason' => 'الأولى مرضت'], $d->version));
    expect($g->fresh()->activeCow->id)->toBe($new->id);
});
