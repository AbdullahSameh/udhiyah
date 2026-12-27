<?php

declare(strict_types=1);

namespace App\Domain\Team;

use App\Domain\Audit\AuditService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\OneTimeCode;
use App\Domain\Shared\Transactions;
use App\Domain\Team\Exceptions\GroupCodeInvalid;
use Carbon\CarbonImmutable;

/** Which Telegram group belongs to the team, and how it is used (D-41). */
final readonly class TeamGroupService
{
    public function __construct(private AuditService $audit) {}

    public function get(): TeamGroup
    {
        $group = TeamGroup::query()->firstOrCreate(['id' => TeamGroup::ID]);

        return $group->wasRecentlyCreated ? $group->refresh() : $group;
    }

    /** The code is returned once and can't be read again. A new one replaces the old one. */
    public function issueCode(ActorContext $actor): string
    {
        $actor->assertActive();
        $code = OneTimeCode::new();
        $this->change(fn (TeamGroup $group) => $group->update([
            'code_hash' => OneTimeCode::hash($code),
            'code_expires_at' => now()->addMinutes(OneTimeCode::MINUTES),
        ]));

        return $code;
    }

    /** A group that was linked before is replaced. */
    public function link(string $code, ActorContext $actor, int $chatId, string $title): TeamGroup
    {
        $actor->assertActive();

        return $this->change(function (TeamGroup $group) use ($code, $actor, $chatId, $title): TeamGroup {
            if ($group->code_hash === null || ! hash_equals($group->code_hash, OneTimeCode::hash($code)) || $group->code_expires_at?->isPast() !== false) {
                throw new GroupCodeInvalid;
            }
            $before = $group->title;
            $isSame = $group->chat_id === $chatId;
            $group->update([
                'chat_id' => $chatId,
                'title' => mb_substr($title, 0, 255),
                'status' => TeamGroupStatus::Active,
                'code_hash' => null,
                'code_expires_at' => null,
                'linked_by_user_id' => $actor->user->id,
                // Nothing older than this is posted (A-54). What waited for the same group still is.
                ...($isSame ? [] : ['linked_at' => now(), 'last_summary_at' => null]),
            ]);
            $this->audit->record($actor, 'team_group.linked', 'team_group', $group->id, before: ['title' => $before], after: ['title' => $group->title]);

            return $group;
        });
    }

    public function unlink(ActorContext $actor): void
    {
        $actor->assertActive();

        $this->change(function (TeamGroup $group) use ($actor): void {
            if ($group->status === TeamGroupStatus::Unlinked) {
                return;
            }
            $this->audit->record($actor, 'team_group.unlinked', 'team_group', $group->id, before: ['title' => $group->title]);
            $group->update([
                'chat_id' => null, 'title' => null, 'status' => TeamGroupStatus::Unlinked,
                'code_hash' => null, 'code_expires_at' => null,
                'linked_by_user_id' => null, 'linked_at' => null, 'last_summary_at' => null,
            ]);
        });
    }

    /** @param string $summaryAt the time in Cairo, such as 22:00 */
    public function updateSettings(ActorContext $actor, string $locale, string $summaryAt, int $overdueHours): TeamGroup
    {
        $actor->assertActive();

        return $this->change(function (TeamGroup $group) use ($actor, $locale, $summaryAt, $overdueHours): TeamGroup {
            $before = $group->only(['locale', 'summary_at', 'overdue_hours']);
            $after = ['locale' => $locale, 'summary_at' => $summaryAt, 'overdue_hours' => $overdueHours];
            if ($after !== $before) {
                $group->update($after);
                $this->audit->record($actor, 'team_group.settings_changed', 'team_group', $group->id, before: $before, after: $after);
            }

            return $group;
        });
    }

    /** True when it changed. A group that isn't linked has no other state. */
    public function setStatus(TeamGroupStatus $status): bool
    {
        return $this->change(function (TeamGroup $group) use ($status): bool {
            if ($group->status === TeamGroupStatus::Unlinked || $group->status === $status) {
                return false;
            }

            return $group->update(['status' => $status]);
        });
    }

    /** Everything until this moment was in a daily summary. */
    public function summarized(CarbonImmutable $until): void
    {
        $this->change(fn (TeamGroup $group) => $group->update(['last_summary_at' => $until]));
    }

    /** Telegram gives a group a new id when it becomes a supergroup. */
    public function moveTo(int $oldChatId, int $newChatId): void
    {
        $this->change(function (TeamGroup $group) use ($oldChatId, $newChatId): void {
            if ($group->chat_id === $oldChatId) {
                $group->update(['chat_id' => $newChatId]);
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(TeamGroup): T  $change
     * @return T
     */
    private function change(callable $change): mixed
    {
        $this->get();

        return Transactions::run(fn () => $change(TeamGroup::query()->lockForUpdate()->findOrFail(TeamGroup::ID)));
    }
}
