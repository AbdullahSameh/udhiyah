<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Presentation\AlertText;
use App\Telegram\Group\TechnicalContact;
use Illuminate\Support\Facades\DB;

/** Who is told when: once when a problem starts, once a day while it lasts, once when it is over (A-60). */
final readonly class Alerts
{
    /** A problem that comes back sooner is the same one. */
    private const int SAME_WITHIN_MINUTES = 30;

    private const int REMIND_AFTER_HOURS = 24;

    public function __construct(private TechnicalContact $contact) {}

    public function report(AlertKind $kind, bool $isWrong, int $count = 0): void
    {
        DB::transaction(function () use ($kind, $isWrong, $count): void {
            $open = SystemAlert::query()->where('kind', $kind)->whereNull('closed_at')->lockForUpdate()->first();

            match (true) {
                $isWrong && $open === null => $this->open($kind, $count),
                $isWrong => $this->goOn($open, $count),
                $open !== null => $this->close($open),
                default => null,
            };
        });
    }

    private function open(AlertKind $kind, int $count): void
    {
        $recent = SystemAlert::query()->where('kind', $kind)->where('closed_at', '>', now()->subMinutes(self::SAME_WITHIN_MINUTES))
            ->orderByDesc('id')->lockForUpdate()->first();
        if ($recent !== null) {
            $recent->update(['closed_at' => null, 'reopened_at' => now(), 'count' => $count]);

            return;
        }

        // Two checks at the same moment: the second one inserts nothing and stays quiet.
        $isNew = SystemAlert::query()->insertOrIgnore(['kind' => $kind->value, 'count' => $count, 'opened_at' => now(), 'told_at' => now()]) === 1;
        if ($isNew && ! $this->tell($kind, fn () => '⚠️ '.AlertText::problem($kind, $count))) {
            // As if the reminder were due: whoever is linked first hears of it at once.
            SystemAlert::query()->where('kind', $kind)->whereNull('closed_at')->update(['told_at' => now()->subHours(self::REMIND_AFTER_HOURS)]);
        }
    }

    private function goOn(SystemAlert $alert, int $count): void
    {
        $alert->count = $count;
        $cameBackToStay = $alert->reopened_at?->lte(now()->subMinutes(self::SAME_WITHIN_MINUTES)) === true;

        if ($cameBackToStay || $alert->told_at->lte(now()->subHours(self::REMIND_AFTER_HOURS))) {
            if ($this->tell($alert->kind, fn () => '⚠️ '.AlertText::problem($alert->kind, $count).' '.AlertText::since($alert->opened_at))) {
                $alert->fill(['told_at' => now(), 'reopened_at' => null]);
            }
        }
        $alert->save();
    }

    private function close(SystemAlert $alert): void
    {
        // Nobody was told that it came back, so nobody has to hear that it is over again.
        if ($alert->reopened_at === null) {
            $this->tell($alert->kind, fn () => '✅ '.AlertText::over($alert->kind));
        }
        $alert->update(['closed_at' => now(), 'reopened_at' => null]);
    }

    /** @param \Closure(): string $text */
    private function tell(AlertKind $kind, \Closure $text): bool
    {
        return $this->contact->tell($text, "alert:{$kind->value}");
    }
}
