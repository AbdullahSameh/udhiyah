<?php

declare(strict_types=1);

namespace App\Filament\Reports;

use App\Domain\Pricing\ChargeResult;
use App\Filament\Support\Show;
use App\Support\Money;

/** One table of a report. The page and the Excel file are both made from it, so they can't differ. */
final readonly class ReportTable
{
    /**
     * @param  list<ReportColumn>  $columns
     * @param  list<array<string, Money|ChargeResult|int|string|null>>  $rows  by column key
     * @param  array<string, Money|ChargeResult|int|string|null>|null  $totals
     * @param  string|null  $note  what the totals leave out
     * @param  list<string|null>  $urls  the page behind each row, for the screen only
     */
    public function __construct(
        public string $title,
        public array $columns,
        public array $rows,
        public ?array $totals = null,
        public ?string $note = null,
        public array $urls = [],
    ) {}

    /** How a value looks on the page. */
    public static function text(Money|ChargeResult|int|string|null $value): string
    {
        return match (true) {
            $value === null || $value === '' => '—',
            $value instanceof Money => Show::money($value),
            $value instanceof ChargeResult => Show::shortCharge($value),
            default => (string) $value,
        };
    }
}
