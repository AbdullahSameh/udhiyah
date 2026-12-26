<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;

it('cancels only empty drafts after 12 hours (A-32)', function () {
    currentSeason();
    account();
    $empty = draft(DraftType::CustomerPayment);
    $ready = draft(DraftType::GroupCreate); // could be confirmed, but nobody answered anything
    $answered = draft(DraftType::CustomerPayment, ['amount' => '500']);
    $message = draft(null, text: 'حولت 50 ألف');
    $lost = app(DraftService::class)->receiptLost(actor(), draft(null));

    $this->travel(11 * 60 + 59)->minutes();
    $this->artisan('telegram:sweep')->assertSuccessful();
    expect($empty->fresh()->state)->toBe(DraftState::Pending);

    $this->travel(2)->minutes();
    $this->artisan('telegram:sweep')->assertSuccessful();
    expect($empty->fresh())->state->toBe(DraftState::Cancelled)->cancelled_by_user_id->toBeNull()
        ->and($ready->fresh()->state)->toBe(DraftState::Cancelled);
    expect($lost->fresh()->state)->toBe(DraftState::Cancelled); // it holds nothing
    foreach ([$answered, $message] as $kept) {
        expect($kept->fresh()->isOpen())->toBeTrue();
    }
    expect(AuditLog::query()->where('action', 'draft.cancelled')->pluck('channel')->unique()->all())->toBe(['system']);
});

it('keeps an operation that was started for a record', function () {
    $s = currentSeason();
    $c = customer();
    $d = draft(DraftType::Reservation, ['customer' => $c->id]);
    $this->travel(3)->days();
    $this->artisan('telegram:sweep')->assertSuccessful();
    expect($d->fresh()->isOpen())->toBeTrue();
});
