<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\OperationDraft;
use App\Telegram\Conversation\CallbackData;
use App\Telegram\Conversation\DraftAction;
use App\Telegram\Screens\ScreenCode;

const BIG = 9_999_999_999;

it('fits every button in 64 bytes', function (DraftType $type) {
    [$d] = readyDraft($type);
    $names = array_map(fn (DraftField $f) => $f->name, app(DraftService::class)->fieldsOf($d));
    $big = (new OperationDraft)->forceFill(['id' => BIG, 'version' => 99_999]);
    foreach ([...$names, 'season'] as $name) {
        foreach (['r'.BIG, '2027-12-31', 'bank_transfer', 'clear'] as $value) {
            expect(strlen(CallbackData::draft(DraftAction::Answer, $big, "{$name}:{$value}")->encode()))->toBeLessThanOrEqual(64)
                ->and(strlen(CallbackData::start($type, $name, $value)->encode()))->toBeLessThanOrEqual(64);
        }
    }
    expect(strlen(CallbackData::draft(DraftAction::Kind, $big, $type->value)->encode()))->toBeLessThanOrEqual(64);
})->with(DraftType::cases());

it('fits screens and warnings too, and refuses anything longer', function () {
    foreach (ScreenCode::cases() as $code) {
        expect(strlen(CallbackData::screen($code, BIG, 9999)->encode()))->toBeLessThanOrEqual(64);
    }
    $big = (new OperationDraft)->forceFill(['id' => BIG, 'version' => 99_999]);
    foreach (DraftWarning::cases() as $w) {
        expect(strlen(CallbackData::draft(DraftAction::Accept, $big, $w->value)->encode()))->toBeLessThanOrEqual(64);
    }
    expect(fn () => CallbackData::draft(DraftAction::Answer, $big, str_repeat('x', 60))->encode())->toThrow(LogicException::class);
});

it('reads what it wrote and nothing else', function () {
    $d = (new OperationDraft)->forceFill(['id' => 7, 'version' => 3]);
    $read = CallbackData::decode(CallbackData::draft(DraftAction::Answer, $d, 'payer:42')->encode());
    expect($read)->action->toBe(DraftAction::Answer)->id->toBe(7)->version->toBe(3)->argument->toBe('payer:42');
    foreach (['', '1', '2|d|a|7|3|x', '1|d|zz|7|3|x', '1|d|a|-7|3|x', '1|d|a|7|3', '1|s|nowhere|1|0', '1|n|nothing||', '1|l|fr', "1|d|a|7|3|x\n", '1|d|a|99999999999999999999|1|x', str_repeat('1|', 40)] as $wrong) {
        expect(CallbackData::decode($wrong))->toBeNull();
    }
});
