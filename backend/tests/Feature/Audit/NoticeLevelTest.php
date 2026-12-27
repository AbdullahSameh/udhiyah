<?php

declare(strict_types=1);

use App\Presentation\NoticeLevel;
use App\Presentation\OperationNotice;

it('has a level and a title for every audit action in the code', function () {
    $actions = auditActions();
    expect(count($actions))->toBeGreaterThan(50);

    foreach ($actions as $action) {
        if (NoticeLevel::of($action) !== NoticeLevel::None) {
            expect(OperationNotice::title($action))->toMatch('/\p{Arabic}/u');
        }
    }
});

it('rings for money and prices and stays quiet for the rest', function () {
    expect(NoticeLevel::of('payment.posted'))->toBe(NoticeLevel::Loud)
        ->and(NoticeLevel::of('season.selling_price_set'))->toBe(NoticeLevel::Loud)
        ->and(NoticeLevel::of('season.details_changed'))->toBe(NoticeLevel::Silent)
        ->and(NoticeLevel::of('cow.weight_recorded'))->toBe(NoticeLevel::Silent)
        ->and(NoticeLevel::of('draft.posted'))->toBe(NoticeLevel::None)
        ->and(fn () => NoticeLevel::of('something.new'))->toThrow(UnhandledMatchError::class);
});
