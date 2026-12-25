<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Seasons\Season;
use App\Domain\Shared\Reason;
use App\Support\Text;

/** An expense that isn't a farm payment: the butcher, transport and so on (D-20). */
final readonly class OtherOutflowData implements PostingData
{
    public const int MAX_PAYEE = 150;

    public function __construct(
        public Season $season,
        public OutflowCategory $category,
        public Movement $movement,
        public string $reason,
        public ?string $payee = null,
    ) {}

    public function columns(): array
    {
        return [
            'season_id' => $this->season->id,
            'type' => TransactionType::OtherOutflow,
            'direction' => Direction::Out,
            'outflow_category' => $this->category,
            'payee_text' => Text::optional($this->payee, 'payee', self::MAX_PAYEE),
            'reason' => Reason::required($this->reason),
            ...$this->movement->columns(),
        ];
    }

    public function lines(): array
    {
        return [];
    }
}
