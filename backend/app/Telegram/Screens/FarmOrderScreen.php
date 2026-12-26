<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\BalanceService;
use App\Models\User;
use App\Presentation\DraftText;

final readonly class FarmOrderScreen implements Screen
{
    public function __construct(private Facts $facts, private FarmService $farms, private BalanceService $balances) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $o = FarmOrder::query()->find($id);
        if ($o === null) {
            return null;
        }
        $isOpen = $o->season->isOpen();
        $counts = $this->farms->counts($o);
        $canMove = $isOpen && ! $this->balances->farmOrderPaid($o)->isZero()
            && FarmOrder::query()->where(['season_id' => $o->season_id, 'farm_id' => $o->farm_id])->whereKeyNot($o->id)->exists();
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type, 'order', $o->id);
        $installments = $isOpen ? $o->installments()->orderBy('seq')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get() : collect();
        $ofInstallment = fn (DraftType $type, FarmInstallment $i) => Button::start(DraftText::type($type).' '.$i->seq, $type, 'installment', $i->id);

        return new Message(implode("\n", $this->facts->farmOrder($o)), [
            ...Rows::of([
                $isOpen ? Button::start(DraftText::type(DraftType::FarmPayment), DraftType::FarmPayment, 'lines', "o{$o->id}") : null,
                $canMove ? Button::start(DraftText::type(DraftType::MoveMoney), DraftType::MoveMoney, 'from', "o{$o->id}") : null,
                $isOpen && $counts->remaining > 0 ? $start(DraftType::CowRegister) : null,
                $counts->registered > 0 ? Button::open(__('Cows'), ScreenCode::Cows, $o->id) : null,
                $isOpen ? $start(DraftType::FarmOrderCount) : null,
                $isOpen ? $start(DraftType::InstallmentAdd) : null,
            ]),
            ...array_values($installments->take(Rows::PER_PAGE)->map(fn (FarmInstallment $i) => [$ofInstallment(DraftType::InstallmentEdit, $i), $ofInstallment(DraftType::InstallmentRemove, $i)])->all()),
            ...Rows::pages($page, $installments->count() > Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::FarmOrder, $o->id, $to)),
            [Button::open($o->farm->name, ScreenCode::Farm, $o->farm_id), Button::menu()],
        ]);
    }
}
