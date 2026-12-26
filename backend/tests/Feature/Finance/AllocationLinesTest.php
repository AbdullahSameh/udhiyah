<?php

declare(strict_types=1);

use App\Domain\Finance\AllocationLines;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;

it('gives a line without an amount what the others leave', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    $lines = AllocationLines::resolve(egp('5000'), [['target' => $a, 'amount' => egp('2000')], ['target' => $b, 'amount' => null]]);

    expect(array_map(fn ($l) => $l->amount->piasters, $lines))->toBe([200_000, 300_000])
        ->and(fn () => AllocationLines::resolve(egp('2000'), [['target' => $a, 'amount' => egp('2000')], ['target' => $b, 'amount' => null]]))
        ->toThrow(AllocationExceedsPayment::class);
});
