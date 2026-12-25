<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Domain\Audit\AuditService;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Money;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/** Changes plain details of a record: names, notes, dates. Prices, shares, weights and money have their own methods. */
final readonly class DetailsEditor
{
    public function __construct(private AuditService $audit) {}

    /**
     * Saves only what differs, and what it was. The caller has locked the record.
     *
     * @template T of Model
     *
     * @param  T  $record
     * @param  array<string, mixed>  $values  by column
     * @param  int|null  $expectedVersion  null for a record without a version
     * @return T
     */
    public function save(ActorContext $actor, string $entity, Model $record, array $values, ?int $expectedVersion = null): Model
    {
        if ($expectedVersion !== null && $record->getAttribute('version') !== $expectedVersion) {
            throw new StaleVersion;
        }

        $old = array_map(self::plain(...), array_combine(array_keys($values), array_map($record->getAttribute(...), array_keys($values))));
        $changed = array_filter(array_map(self::plain(...), $values), fn (mixed $value, string $key) => $value !== $old[$key], ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return $record;
        }

        $record->update([
            ...array_intersect_key($values, $changed),
            ...($expectedVersion === null ? [] : ['version' => $expectedVersion + 1]),
        ]);
        $this->audit->record($actor, "{$entity}.details_changed", $entity, $record->getKey(), array_intersect_key($old, $changed), $changed);

        return $record->refresh();
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            $value instanceof Money => $value->piasters,
            default => $value,
        };
    }
}
