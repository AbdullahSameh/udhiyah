<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Reservations\Exceptions\ReservationNotActive;
use App\Domain\Reservations\ReservationService;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Support\ShareFraction;

beforeEach(fn () => $this->svc = app(ReservationService::class));
it('books before any price, weight, group or cow exists (AC-01, FR-03)', function () {
    $r = $this->svc->create(actor(), season(), customer(), ShareFraction::parse('1/4'));
    expect($r)->status->toBe(ReservationStatus::Active)->share_units->toBe(105)->and((string) $r->share())->toBe('1/4');
});
it('allows several reservations per customer with beneficiaries (D-02, D-03)', function () {
    $s = season();
    $c = customer();
    $this->svc->create(actor(), $s, $c, ShareFraction::parse('1/1'));
    $son = $this->svc->create(actor(), $s, $c, ShareFraction::parse('1/7'), 'محمد أحمد');
    $blank = $this->svc->create(actor(), $s, $c, ShareFraction::parse('1/7'), '   ');
    expect($c->reservations()->count())->toBe(3)->and($son->beneficiary_name)->toBe('محمد أحمد')->and($blank->beneficiary_name)->toBeNull();
});
it('changes an unassigned share with a reason and audit', function () {
    $r = $this->svc->changeShare(actor(), reservation(season(), customer()), ShareFraction::parse('1/2'), 'طلب العميل');
    expect($r->share_units)->toBe(210)->and(AuditLog::where('action', 'reservation.share_changed')->sole()->reason)->toBe('طلب العميل');
});
it('cancels with a reason, only once', function () {
    $r = $this->svc->cancel(actor(), reservation(season(), customer()), 'اعتذر');
    expect($r)->status->toBe(ReservationStatus::Cancelled)->cancel_reason->toBe('اعتذر')
        ->and(fn () => $this->svc->cancel(actor(), $r, 'x'))->toThrow(ReservationNotActive::class)
        ->and(fn () => $this->svc->changeShare(actor(), $r, ShareFraction::parse('1/2'), 'x'))->toThrow(ReservationNotActive::class);
});
it('refuses changes in a closed season', function () {
    $s = season();
    $r = reservation($s, customer());
    app(SeasonService::class)->close(actor(), $s, 'x');
    expect(fn () => $this->svc->create(actor(), $s->fresh(), customer('01012345678'), ShareFraction::parse('1/4')))->toThrow(SeasonClosed::class)
        ->and(fn () => $this->svc->cancel(actor(), $r, 'x'))->toThrow(SeasonClosed::class);
});
it('requires a reason to change a share or cancel, and ignores the same share', function () {
    $r = reservation(season(), customer());
    expect(fn () => $this->svc->changeShare(actor(), $r, ShareFraction::parse('1/2'), ' '))->toThrow(ReasonRequired::class)
        ->and(fn () => $this->svc->cancel(actor(), $r, ''))->toThrow(ReasonRequired::class)
        ->and($this->svc->changeShare(actor(), $r, ShareFraction::parse('2/8'), 'نفس الحصة')->version)->toBe(1)
        ->and(AuditLog::where('action', 'reservation.share_changed')->count())->toBe(0);
});
