<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\TransactionType;
use App\Models\User;
use App\Presentation\DraftText;
use App\Presentation\Show;

final readonly class TransactionScreen implements Screen
{
    public function __construct(private Facts $facts) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $tx = FinancialTransaction::query()->find($id);
        if ($tx === null) {
            return null;
        }
        $isOpen = $tx->season->isOpen();
        $canCorrect = $isOpen && $tx->isReversible();
        $canAllocate = $isOpen && ! $tx->isReversed() && in_array($tx->type, [TransactionType::CustomerPayment, TransactionType::FarmPayment], true);
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type, 'transaction', $tx->id);
        $allocations = $canAllocate ? $tx->activeAllocations()->with(['reservation', 'farmOrder', 'installment.order'])->orderBy('id')->limit(Rows::PER_PAGE)->get() : collect();
        $linked = array_filter([$tx->correctionOf, $tx->reverses, $tx->reversedBy, $tx->correctedBy]);

        return new Message(implode("\n", $this->facts->transaction($tx)), [
            ...Rows::of([
                $canAllocate && ! $tx->unallocated()->isZero() ? $start(DraftType::Allocate) : null,
                ...array_values($allocations->map(fn (PaymentAllocation $p) => Button::start(Show::join(DraftText::type(DraftType::VoidAllocation), self::target($p)), DraftType::VoidAllocation, 'allocation', $p->id))->all()),
            ], 1),
            ...Rows::of([
                $canCorrect ? $start(DraftType::Correction) : null,
                $canCorrect ? $start(DraftType::Reversal) : null,
                $isOpen ? $start(DraftType::AttachReceipt) : null,
                ...array_values(array_map(fn (FinancialTransaction $other) => Button::open($other->reference, ScreenCode::Transaction, $other->id), collect($linked)->unique('id')->all())),
                $tx->customer === null ? null : Button::open($tx->customer->name, ScreenCode::Customer, $tx->customer->id),
                $tx->farm === null ? null : Button::open($tx->farm->name, ScreenCode::Farm, $tx->farm->id),
            ]),
            [Button::menu()],
        ]);
    }

    private static function target(PaymentAllocation $p): string
    {
        $target = $p->target();

        return $target instanceof FarmInstallment ? $target->order->reference.'/'.$target->seq : $target->reference;
    }
}
