<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\DraftType;
use App\Domain\Finance\TransactionType;
use App\Presentation\Notice;
use App\Presentation\OperationNotice;
use App\Telegram\Conversation\StartLink;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A notice with the links that open its records in the private chat. */
final class NoticeMessage
{
    /** One operation that can't be described must not hold up others, or the one who confirmed it. */
    public static function notice(int $operation): ?Notice
    {
        try {
            return DB::transaction(fn () => app(OperationNotice::class)->for($operation));
        } catch (Throwable $e) {
            report($e);

            return OperationNotice::short($operation);
        }
    }

    public static function for(Notice $notice): Message
    {
        $tx = $notice->about?->isReversible() === true ? $notice->about : null;
        $lacksReceipt = $tx !== null && in_array($tx->type, [TransactionType::CustomerPayment, TransactionType::FarmPayment], true) && ! $tx->receipts()->exists();

        return new Message($notice->text, Rows::of([
            $notice->reference === null ? null : Button::link(__('Open the operation'), StartLink::open($notice->reference)),
            $notice->customer === null || $notice->customer->reference === $notice->reference ? null : Button::link(__('Open the customer'), StartLink::open($notice->customer->reference)),
            $tx === null ? null : Button::link(__('Correct it'), StartLink::start(DraftType::Correction, $tx->reference)),
            $lacksReceipt ? Button::link(__('Add a receipt'), StartLink::start(DraftType::AttachReceipt, $tx->reference)) : null,
        ]));
    }
}
