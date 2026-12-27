<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use RuntimeException;

/** Undoes the note that an operation was told, so it is told later. */
final class NotToldYet extends RuntimeException {}
