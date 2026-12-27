<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Intake;

/** What a message in the team group is, judged by its words alone (A-40, A-55). */
enum MessageKind
{
    /** An operation. */
    case Recognized;
    /** It looks like one, but something is missing or not understood: the bot asks. */
    case Unclear;
    /** Not for the bot. It is never stored. */
    case Talk;
}
