<?php

declare(strict_types=1);

namespace App\Presentation;

use UnhandledMatchError;

/** How much attention the team gets for something that was saved. */
enum NoticeLevel: int
{
    case None = 0;
    /** Posted without a sound. */
    case Silent = 1;
    case Loud = 2;

    /** Not worth a message by themselves. */
    public const array NEVER_TOLD = ['draft.posted', 'draft.cancelled', 'draft.discarded', 'telegram.refused', 'team_group.linked', 'team_group.unlinked'];

    /** An action nobody thought about fails here, and in NoticeLevelTest before that. */
    public static function of(string $action): self
    {
        if (in_array($action, self::NEVER_TOLD, true)) {
            return self::None;
        }

        return match ($action) {
            'payment.posted', 'refund.posted', 'farm_payment.posted', 'other_outflow.posted', 'transfer.posted',
            'transaction.reversed', 'transaction.corrected', 'allocation.created', 'allocation.voided', 'allocation.moved',
            'reservation.created', 'reservation.share_changed', 'reservation.cancelled', 'reservation.kept_amount_set',
            'season.created', 'season.current_set', 'season.closed', 'season.reopened', 'season.selling_price_set', 'season.slaughter_fee_set',
            'farm.season_price_set',
            'account.created', 'account.renamed', 'account.opening_balance_set', 'account.activated', 'account.deactivated',
            'user.created', 'user.updated', 'user.password_set', 'user.activated', 'user.deactivated',
            'telegram.linked', 'telegram.unlinked', 'team_group.settings_changed' => self::Loud,

            'customer.created', 'customer.renamed', 'customer.phone_added', 'customer.phone_primary_set', 'customer.phone_released', 'customer.details_changed',
            'group.created', 'group.member_added', 'group.member_removed', 'group.member_moved', 'group.cow_assigned', 'group.cow_unassigned',
            'group.closed', 'group.reopened', 'group.details_changed',
            'cow.registered', 'cow.tag_set', 'cow.weight_recorded', 'cow.removed',
            'farm.created', 'farm.details_changed', 'farm_owner.created', 'farm_owner.details_changed',
            'farm_order.created', 'farm_order.count_amended', 'farm_order.details_changed',
            'farm_installment.created', 'farm_installment.removed', 'farm_installment.details_changed',
            'receipt.attached', 'reservation.details_changed', 'season.details_changed' => self::Silent,

            default => throw new UnhandledMatchError($action),
        };
    }
}
