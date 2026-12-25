<?php

declare(strict_types=1);

namespace App\Filament\Reports;

final readonly class ReportColumn
{
    public function __construct(public string $key, public string $label, public bool $isAmount = false) {}
}
