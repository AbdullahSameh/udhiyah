<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\DraftService;
use App\Domain\Reports\ReportService;
use App\Domain\Reports\TeamActivity;
use App\Domain\Shared\BusinessDate;
use App\Domain\Team\TeamGroupService;
use App\Models\User;
use App\Presentation\NoticeLevel;
use App\Presentation\Show;
use App\Support\Money;
use App\Telegram\Conversation\StartLink;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;
use App\Telegram\Transport\OutboxMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Everything recorded since the last summary, once a day (A-52). */
final readonly class DailySummary
{
    /** A period longer than this says when it began. */
    private const int HOURS = 25;

    public function __construct(
        private TeamGroupService $groups,
        private TeamMessages $group,
        private ReportService $reports,
        private DraftService $drafts,
    ) {}

    public function send(): void
    {
        $group = $this->groups->get();
        $today = BusinessDate::today()->toDateString();
        $due = CarbonImmutable::parse("{$today} {$group->summary_at}", config()->string('app.display_timezone'));
        $after = $group->last_summary_at ?? $group->linked_at;
        $key = "summary:{$today}";
        if ($after === null || now()->lessThan($due)
            || ($group->last_summary_at === null && $after->greaterThan($due)) // linked this evening: the first one comes tomorrow
            || OutboxMessage::query()->where('dedupe_key', $key)->exists()) {
            return;
        }
        // What is being saved right now is left for the next one.
        $until = now()->toImmutable()->subMinute();
        if ($until->lessThanOrEqualTo($after)) {
            return;
        }
        DB::transaction(function () use ($after, $until, $today, $key): void {
            if ($this->group->post(fn () => $this->message($today, $after, $until), $key) !== null) {
                $this->groups->summarized($until);
            }
        });
    }

    private function message(string $today, CarbonImmutable $after, CarbonImmutable $until): Message
    {
        $activity = $this->reports->activity($after, $until, NoticeLevel::NEVER_TOLD);
        $title = '📊 '.__('Summary of :date', ['date' => $today]);
        $lines = $activity->operations() === 0
            ? [$title.' — '.__('No operation was recorded.')]
            : [
                $title,
                ...($after->lessThan($until->subHours(self::HOURS)) ? [__('Everything since :time', ['time' => Show::dateTime($after)])] : []),
                '',
                ...self::money($activity),
                '',
                ...self::counts($activity),
            ];
        $unfinished = $this->drafts->unfinished();
        if ($unfinished->isNotEmpty()) {
            $oldest = $unfinished->firstOrFail();
            array_push($lines, '', '⏰ '.__('Unfinished operations').': '.$unfinished->count(),
                __('The oldest one').': '.Show::join($oldest->reference, $oldest->created_at->diffForHumans()));
        }

        return new Message(implode("\n", $lines), $unfinished->isEmpty() ? [] : Rows::of([Button::link(__('Unfinished operations'), StartLink::pending())]));
    }

    /** @return list<string> */
    private static function money(TeamActivity $activity): array
    {
        $flow = $activity->cashFlow;
        $optional = array_filter([
            __('Refunded to customers') => $flow->customerRefunds,
            __('Paid to farms') => $flow->farmPayments,
            __('Paid to the butcher') => $flow->slaughtering,
            __('Other expenses') => $flow->otherOutflows,
        ], fn (Money $amount) => ! $amount->isZero());
        $amounts = [__('Received from customers') => $flow->customerPayments, ...$optional, __('Net cash flow (not profit)') => $flow->net()];

        return array_map(fn (string $label, Money $amount) => $label.': '.Show::money($amount), array_keys($amounts), $amounts);
    }

    /** @return list<string> */
    private static function counts(TeamActivity $activity): array
    {
        $counts = array_filter([
            __('New reservations') => $activity->reservations,
            __('Cancelled reservations') => $activity->cancelledReservations,
            __('Corrections and reversals') => $activity->corrections,
            __('With an earlier date') => $activity->backDated,
        ]);
        $names = User::query()->whereKey(array_keys($activity->operationsByUser))->pluck('name', 'id');
        $people = array_map(fn (int $user, int $count) => "{$names[$user]} {$count}", array_keys($activity->operationsByUser), $activity->operationsByUser);

        return [
            ...array_map(fn (string $label, int $count) => "{$label}: {$count}", array_keys($counts), $counts),
            __('Operations').': '.Show::join(...$people),
        ];
    }
}
