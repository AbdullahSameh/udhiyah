<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\Exceptions\DraftIncomplete;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;

class MoveMoneyOperation extends Operation
{
    public function fields(Answers $a): array
    {
        $from = $a->target('from');

        return [
            new DraftField('from', FieldKind::Target, options: ['either' => true]),
            new DraftField('to', FieldKind::Target, options: ['after' => ['from'], 'except' => $from?->id, ...match (true) {
                $from instanceof Reservation => ['first' => $from->customer_id],
                $from instanceof FarmOrder => ['farm' => $from->farm_id, 'orders_only' => true],
                default => [],
            }]),
            new DraftField('amount', FieldKind::Money),
            self::reason(),
        ];
    }

    public function seasonOf(Answers $a): ?int
    {
        return $a->target('from')?->season_id;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        [$from, $to] = [$a->target('from'), $a->target('to')];
        if ($from === null || $to === null || $from instanceof FarmInstallment || $to instanceof FarmInstallment) {
            throw new DraftIncomplete;
        }
        $this->tools->allocations->moveMoney($actor, $from, $to, self::need($a->money('amount')), (string) $a->text('reason'));

        return new Posted([$from, $to]);
    }
}
