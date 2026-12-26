<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use Illuminate\Database\Eloquent\Model;

/** What an operation saved or changed. The first record is what it was about. */
final readonly class Posted
{
    /** @var array<string, class-string<Model>> */
    public const array TYPES = [
        'transaction' => FinancialTransaction::class,
        'reservation' => Reservation::class,
        'customer' => Customer::class,
        'group' => CowGroup::class,
        'farm' => Farm::class,
        'farm_order' => FarmOrder::class,
        'cow' => Cow::class,
        'season' => Season::class,
    ];

    /** @param non-empty-list<FinancialTransaction|Reservation|Customer|CowGroup|Farm|FarmOrder|Cow|Season> $records */
    public function __construct(public array $records) {}

    public function transaction(): ?FinancialTransaction
    {
        return array_find($this->records, fn (Model $record) => $record instanceof FinancialTransaction);
    }

    /** @return array{records: list<array{type: string, id: int, reference: string}>} */
    public function toResult(): array
    {
        return ['records' => array_map(fn (Model $record): array => [
            'type' => (string) array_find_key(self::TYPES, fn (string $class) => $record instanceof $class),
            'id' => $record->getKey(),
            'reference' => $record instanceof Farm || $record instanceof Season ? $record->name : $record->getAttribute('reference'),
        ], $this->records)];
    }
}
