<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Monitoring\AlertKind;
use Carbon\CarbonInterface;

/** What a technical problem means and what to do. Never with data of a customer. */
final class AlertText
{
    public static function title(AlertKind $kind): string
    {
        return match ($kind) {
            AlertKind::Workers => __('The bot has stopped'),
            AlertKind::Telegram => __('Messages are waiting'),
            AlertKind::Webhook => __('The connection to Telegram'),
            AlertKind::FailedUpdates => __('Messages that could not be handled'),
            AlertKind::FailedMessages => __('Messages that could not be sent'),
            AlertKind::Errors => __('Unexpected errors'),
            AlertKind::Disk => __('Space on the server'),
            AlertKind::Finance => __('Figures that do not add up'),
        };
    }

    public static function problem(AlertKind $kind, int $count): string
    {
        return match ($kind) {
            AlertKind::Workers => __('The bot does not answer: the program that handles its messages has stopped. Nothing is lost, messages are kept. Start horizon again on the server.'),
            AlertKind::Telegram => __('The bot is late: messages have been waiting for more than 5 minutes. Nothing is lost. Look at the log of horizon on the server.'),
            AlertKind::Webhook => __('Telegram does not reach the bot. New messages wait at Telegram for 24 hours. Check telegram:webhook info on the server, then connect it again.'),
            AlertKind::FailedUpdates => __('The bot could not handle a message (:count). The sender was told, and nothing was saved. Look at the log.', ['count' => $count]),
            AlertKind::FailedMessages => __('Telegram did not accept messages of the bot (:count). What was saved is safe, but someone may not have heard of it.', ['count' => $count]),
            AlertKind::Errors => __('Unexpected errors in the system (:count). Look at the log.', ['count' => $count]),
            AlertKind::Disk => __('The server is running out of space. When it is full, nothing can be saved.'),
            AlertKind::Finance => __('The nightly check found figures that do not add up (:count). Nothing was changed. The details are in the log.', ['count' => $count]),
        };
    }

    public static function since(CarbonInterface $at): string
    {
        return __('This has been going on since :time.', ['time' => Show::dateTime($at)]);
    }

    public static function over(AlertKind $kind): string
    {
        return __('Over: :problem', ['problem' => self::title($kind)]);
    }
}
