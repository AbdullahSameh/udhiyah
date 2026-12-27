<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Team\TeamGroupService;
use App\Presentation\DraftText;
use App\Presentation\Show;
use App\Telegram\Conversation\StartLink;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reminds the group once of an operation that nobody finished (A-51). */
final readonly class TeamReminders
{
    private const int FROM_HOUR = 9;

    private const int UNTIL_HOUR = 22;

    private const int MAX_LINES = 10;

    public function __construct(private TeamGroupService $groups, private TeamMessages $group, private DraftService $drafts) {}

    public function send(): void
    {
        $hour = now()->setTimezone(config()->string('app.display_timezone'))->hour;
        if ($hour < self::FROM_HOUR || $hour >= self::UNTIL_HOUR) {
            return;
        }
        $group = $this->groups->get();
        $due = $this->drafts->unfinished(fn ($query) => $query
            ->where('updated_at', '<=', now()->subHours($group->overdue_hours))
            ->where('updated_at', '>=', $group->linked_at) // nothing old (A-54)
            ->whereNotIn('id', DraftReminder::query()->select('draft_id')));
        if ($due->isEmpty()) {
            return;
        }
        DB::transaction(function () use ($due): void {
            $message = $this->group->post(fn () => self::message($due), "reminder:{$due->firstOrFail()->id}");
            if ($message !== null) {
                DraftReminder::query()->insertOrIgnore($due->map(fn (OperationDraft $d) => ['draft_id' => $d->id, 'reminded_at' => now()])->all());
            }
        });
    }

    /** @param Collection<int, OperationDraft> $due */
    private static function message(Collection $due): Message
    {
        $lines = $due->take(self::MAX_LINES)->map(fn (OperationDraft $d) => '• '.Show::join(
            $d->reference, DraftText::type($d->type), DraftText::nameAndAmount($d), $d->createdBy->name, $d->created_at->diffForHumans(),
        ))->all();
        $more = $due->count() - self::MAX_LINES;

        return new Message(implode("\n", [
            '⏰ '.__('Not saved yet. Finish or cancel:'),
            '',
            ...$lines,
            ...($more > 0 ? [__('And :count more', ['count' => $more])] : []),
        ]), Rows::of([Button::link(__('Unfinished operations'), StartLink::pending())]));
    }
}
