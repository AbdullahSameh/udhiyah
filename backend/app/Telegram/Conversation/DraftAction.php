<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

/** What a button under an operation does. The value is part of the button's data. */
enum DraftAction: string
{
    case Answer = 'a';
    /** Asks for one field again. */
    case Ask = 'q';
    /** Another page of the choices. */
    case Page = 'p';
    /** The list of all fields. */
    case Edit = 'e';
    case View = 'v';
    case Confirm = 'c';
    /** "Yes, save it anyway". */
    case Accept = 'w';
    case Cancel = 'x';
    case Kind = 'k';
    /** Asks for the kind again. */
    case OtherKind = 'o';
    case WithoutReceipt = 'n';
    case Split = 'l';
    /** After saving: the second number of the message. */
    case AddPhone = 'h';
    /** In the group: the bot took talk for an operation. */
    case NotAnOperation = 'z';
    /** In the group: whether the photo that was sent is the receipt of this operation. */
    case HeldPhoto = 'r';
}
