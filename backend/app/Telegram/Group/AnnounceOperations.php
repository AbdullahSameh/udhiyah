<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Audit\AuditLog;
use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupService;
use App\Presentation\Notice;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\SendOptions;
use Closure;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/**
 * Tells the group what was saved. It looks for operations nobody was told about, so nothing that saves money knows of
 * it, waits for it or can fail because of it.
 */
class AnnounceOperations implements ShouldBeUnique, ShouldQueue
{
    use Localizable, Queueable;

    /** Every 10 seconds: Telegram takes 20 messages a minute in a group. */
    private const int MAX_PER_RUN = 3;

    private const int MAX_CHECKED = 100;

    /** How long the card of an operation has to show that it was saved. */
    private const int CARD_MINUTES = 10;

    public int $tries = 1;

    /** Seconds after which another run may start although this one never ended. */
    public int $uniqueFor = 120;

    public function handle(TeamGroupService $groups): void
    {
        $group = $groups->get();
        if (! $group->isActive()) {
            return; // told later: what is missing stays missing
        }
        $this->attempt(fn () => app(HeldPhotos::class)->expire());
        // Before the notices: a card that was confirmed elsewhere is the notice of its operation.
        $this->attempt(fn () => app(GroupCards::class)->refresh());
        $this->announceNext($group);
        $this->attempt(fn () => app(TeamReminders::class)->send());
        $this->attempt(fn () => app(DailySummary::class)->send());
    }

    private function announceNext(TeamGroup $group): void
    {
        $posted = 0;
        foreach ($this->waiting($group) as $operation) {
            if ($posted === self::MAX_PER_RUN) {
                return;
            }
            $posted += $this->announce($group, $operation) ? 1 : 0;
        }
    }

    /** One step that fails must not stop the others. */
    private function attempt(Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Not "after the last one": an operation can be committed after one with a higher number.
     *
     * @return list<int>
     */
    private function waiting(TeamGroup $group): array
    {
        return array_values(AuditLog::query()->select('operation_id')->distinct()
            ->whereNotNull('operation_id')
            ->where('created_at', '>=', $group->linked_at)
            ->whereNotExists(AnnouncedOperation::query()->selectRaw('1')->whereColumn('announced_operations.operation_id', 'audit_logs.operation_id'))
            ->orderBy('operation_id')->limit(self::MAX_CHECKED)->pluck('operation_id')->all());
    }

    /** True when something was posted. */
    private function announce(TeamGroup $group, int $operation): bool
    {
        try {
            return DB::transaction(function () use ($group, $operation): bool {
                if (AnnouncedOperation::query()->insertOrIgnore(['operation_id' => $operation, 'announced_at' => now()]) === 0) {
                    return false; // another run was faster
                }
                if ($this->isLeftToItsCard($operation)) {
                    throw new NotToldYet;
                }
                $notice = $this->withLocale($group->locale, fn () => NoticeMessage::notice($operation));
                if ($notice === null) {
                    return false;
                }
                $message = app(TeamMessages::class)->post(fn () => NoticeMessage::for($notice), "notice:{$operation}",
                    new SendOptions(silent: ! $notice->isLoud, replyTo: $this->messageAbout($notice, $group)));
                if ($message === null) {
                    throw new NotToldYet; // it was paused meanwhile: told later
                }
                AnnouncedOperation::query()->whereKey($operation)->update(['outbox_id' => $message->id]);

                return true;
            });
        } catch (NotToldYet) {
            return false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The card in the group becomes the notice of its operation. If that doesn't happen, it is told like any other. */
    private function isLeftToItsCard(int $operation): bool
    {
        $draft = AuditLog::query()->where(['operation_id' => $operation, 'action' => 'draft.posted'])->value('entity_id');
        $card = $draft === null ? null : GroupCard::query()->with(['draft', 'message'])->find($draft);

        return $card !== null && $card->shown !== GroupCard::stateOf($card->draft) && ($card->message?->status === OutboxStatus::Pending || $card->draft->posted_at?->greaterThan(now()->subMinutes(self::CARD_MINUTES)));
    }

    /** Telegram's id of the message about the transaction that was corrected or reversed. */
    private function messageAbout(Notice $notice, TeamGroup $group): ?int
    {
        if ($notice->original === null) {
            return null;
        }
        $operation = AuditLog::query()->where(['entity_type' => 'financial_transaction', 'entity_id' => $notice->original->id])
            ->where('action', 'like', '%.posted')->value('operation_id');
        $message = AnnouncedOperation::query()->with('message')->find($operation)?->message;

        return $message instanceof OutboxMessage && $message->chat_id === $group->chat_id ? $message->telegram_message_id : null;
    }
}
