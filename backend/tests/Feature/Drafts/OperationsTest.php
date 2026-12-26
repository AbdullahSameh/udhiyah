<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\SeasonClosed;

it('has an example of every operation', function () {
    expect(array_keys(operationCases()))->toEqualCanonicalizing(array_column(DraftType::cases(), 'value'));
});

it('saves exactly what was confirmed', function (DraftType $type) {
    [$draft, $check] = readyDraft($type);
    expect($draft->state)->toBe(DraftState::NeedsReview);

    $posted = post($draft);

    expect($posted->state)->toBe(DraftState::Posted)->and($posted->result['records'])->not->toBeEmpty();
    $check();
})->with(DraftType::cases());

it('saves nothing in a closed season', function (DraftType $type) {
    $s = season();
    [$draft] = readyDraft($type, $s);
    app(SeasonService::class)->close(actor(), $s->fresh(), 'انتهى');

    expect(fn () => post($draft))->toThrow(SeasonClosed::class)->and($draft->fresh()->state)->toBe(DraftState::NeedsReview);
})->with(array_filter(DraftType::cases(), fn (DraftType $t) => ! str_starts_with($t->value, 'customer_') && $t !== DraftType::FarmCreate || $t === DraftType::CustomerPayment));
