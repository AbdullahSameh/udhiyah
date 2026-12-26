<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Finance\BalanceService;
use App\Domain\Reservations\Reservation;
use App\Models\User;
use App\Presentation\DraftText;
use App\Presentation\Show;

final readonly class ReservationScreen implements Screen
{
    public function __construct(private Facts $facts, private BalanceService $balances) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $r = Reservation::query()->find($id);
        if ($r === null) {
            return null;
        }
        $member = $r->activeMembership;
        $isOpen = $r->season->isOpen();
        $canChange = $isOpen && $r->isActive();
        $hasMoney = $isOpen && ! $this->balances->available($r)->isZero();
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type, 'reservation', $r->id);

        return new Message(implode("\n", $this->facts->reservation($r)), [
            ...Rows::of([
                $canChange ? Button::start(DraftText::type(DraftType::CustomerPayment), DraftType::CustomerPayment, 'lines', "r{$r->id}") : null,
                $hasMoney ? $start(DraftType::Refund) : null,
                $hasMoney ? Button::start(DraftText::type(DraftType::MoveMoney), DraftType::MoveMoney, 'from', "r{$r->id}") : null,
                $isOpen && ! $r->isActive() && ! $this->balances->reservationNetPaid($r)->isZero() ? $start(DraftType::KeptAmount) : null,
                $canChange ? $start(DraftType::ReservationShare) : null,
                $canChange && $member === null ? $start(DraftType::GroupAddMember) : null,
                $canChange && $member?->group->isOpen() === true ? Button::start(DraftText::type(DraftType::GroupMoveMember), DraftType::GroupMoveMember, 'member', $member->id) : null,
                $canChange && $member?->group->isOpen() === true ? Button::start(DraftText::type(DraftType::GroupRemoveMember), DraftType::GroupRemoveMember, 'member', $member->id) : null,
                $isOpen ? $start(DraftType::ReservationDetails) : null,
                $canChange ? $start(DraftType::ReservationCancel) : null,
                $member === null ? null : Button::open($member->group->reference, ScreenCode::Group, $member->group_id),
                Button::open(Show::join($r->customer->name), ScreenCode::Customer, $r->customer_id),
            ]),
            [Button::menu()],
        ]);
    }
}
