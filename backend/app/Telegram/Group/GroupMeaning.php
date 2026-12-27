<?php

declare(strict_types=1);

namespace App\Telegram\Group;

/** What something in the group is to the bot. Everything else is talk, and nothing of it is stored. */
enum GroupMeaning
{
    /** Links the group with the code from the panel. */
    case Link;
    /** /menu: the message with the links to the private chat. */
    case Menu;
    case Press;
    /** Someone came into the group. */
    case Joined;
    /** The group has a new id. */
    case Moved;
    /** A new operation, clear or not. */
    case Entry;
    /** A reply to a card: always an answer. */
    case Reply;
    /** An answer without a reply: the whole message is a number, an amount, a share, a date or a payment method. */
    case Answer;
    /** A message that gives several things a card still misses. */
    case Completion;
    /** Another photo of an album whose first one opened an operation. */
    case Album;
    /** A photo or PDF without an operation: it may be a receipt. Its caption is not stored. */
    case Photo;
    /** A message that was used, or would be an operation now, was changed. */
    case Edited;
    /** Talk that may be meant as an answer: the bot says once per question how to answer. Its text is not stored. */
    case Hint;
    /** The same for a reply, also one that says a saved operation is wrong, or for something that could be an operation: said every time. */
    case SureHint;

    public function isHint(): bool
    {
        return $this === self::Hint || $this === self::SureHint;
    }

    /** Whether a photo that comes with it belongs to an operation, and may be fetched. */
    public function takesFile(): bool
    {
        return in_array($this, [self::Entry, self::Reply, self::Completion, self::Album], true);
    }
}
