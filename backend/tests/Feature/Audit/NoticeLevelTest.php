<?php

declare(strict_types=1);

use App\Presentation\NoticeLevel;
use App\Presentation\OperationNotice;
use Illuminate\Support\Facades\File;

/** @return list<string> every action the code writes to the log */
function auditActions(): array
{
    $written = collect(File::allFiles(app_path('Domain')))->merge(File::allFiles(app_path('Telegram')))
        ->flatMap(fn ($f) => preg_match_all('/->record(?:System)?\([^;]*;/', $f->getContents(), $m) ? $m[0] : [])
        ->flatMap(fn (string $call) => preg_match_all("/'([a-z_]+\.[a-z_]+)'/", $call, $m) ? $m[1] : []);
    $details = collect(File::allFiles(app_path('Domain')))->flatMap(fn ($f) => preg_match_all("/details->save\(\\\$actor, '(\w+)'/", $f->getContents(), $m) ? $m[1] : []);

    return $written->merge($details->map(fn (string $entity) => "{$entity}.details_changed"))->merge(['season.selling_price_set', 'season.slaughter_fee_set'])->unique()->sort()->values()->all();
}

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
