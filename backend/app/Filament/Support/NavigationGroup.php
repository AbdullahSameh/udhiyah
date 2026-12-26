<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Support\Contracts\HasLabel;

/** The headings of the side menu, in this order. Pages without one come first. */
enum NavigationGroup implements HasLabel
{
    case Money;
    case Reports;
    case Settings;

    public function getLabel(): string
    {
        return match ($this) {
            self::Money => __('Money'),
            self::Reports => __('Reports'),
            self::Settings => __('Settings'),
        };
    }
}
