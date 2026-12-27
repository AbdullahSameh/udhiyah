<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Team\TeamGroupService;
use App\Domain\Team\TeamGroupStatus;
use App\Domain\Users\TelegramLink;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\TelegramClient;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramRequestFailed;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;

/** Whether only users of the system are in the team group, and whether the bot can work there (A-50). */
final readonly class TeamGroupCheck
{
    use Localizable;

    private const string PRIVACY_TOLD = 'team-group:privacy-told';

    public function __construct(
        private TeamGroupService $groups,
        private TelegramClient $telegram,
        private TeamMessages $group,
        private TelegramOutbox $outbox,
    ) {}

    /** Asks Telegram. Never call it inside a transaction. */
    public function run(): void
    {
        $chat = $this->groups->get()->chat_id;
        if ($chat === null) {
            return;
        }
        try {
            $members = (int) $this->telegram->call('getChatMemberCount', ['chat_id' => $chat]);
            $bot = (array) $this->telegram->call('getMe');
            $expected = $this->usersIn($chat) + 1;
        } catch (TelegramRequestFailed $e) {
            $this->failed($e, $chat);

            return;
        }
        $this->tellAboutPrivacyMode(($bot['can_read_all_group_messages'] ?? true) === true);
        $members > $expected ? $this->pause() : $this->resume();
    }

    /** What an error of Telegram says about the group. False when it says nothing. */
    public function failed(TelegramRequestFailed $e, int $chat): bool
    {
        if ($e->migratedTo !== null) {
            $this->moveTo($chat, $e->migratedTo);

            return true;
        }
        $isGone = $e->status === 403 || ($e->status === 400 && str_contains($e->description, 'chat not found'));
        if (! $isGone || $chat !== $this->groups->get()->chat_id) {
            return false;
        }
        DB::transaction(function (): void {
            if ($this->groups->setStatus(TeamGroupStatus::Unreachable)) {
                $this->tellLinker(fn () => __('The bot cannot reach the team group. Add it to the group again; what was saved meanwhile is posted then.'));
            }
        });

        return true;
    }

    /** Someone who isn't a user is in the group: nothing is posted or taken until they have left. */
    public function pause(): void
    {
        DB::transaction(function (): void {
            // Before the state changes, because nothing is posted afterwards.
            $this->groups->get()->status === TeamGroupStatus::Paused ?: $this->group->post(
                fn () => new Message('⏸️ '.__('The bot has stopped in this group, because someone here is not a user of the system. Operations written now are not recorded.')), OutboxMessage::PAUSED.Str::ulid());
            if ($this->groups->setStatus(TeamGroupStatus::Paused)) {
                $this->tellLinker(fn () => __('Someone in the team group is not a user of the system, so nothing is posted or recorded there. It continues a few minutes after they have left the group.'));
            }
        });
    }

    /** Telegram gives a group a new id when it becomes a supergroup. Messages there have new numbers too. */
    public function moveTo(int $old, int $new): void
    {
        DB::transaction(function () use ($old, $new): void {
            // First, and without waiting: the worker that has one of them takes the other locks after it.
            TelegramUpdate::query()->where(['chat_id' => $old, 'status' => UpdateStatus::Received])->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->get()
                ->each(fn (TelegramUpdate $u) => $u->inChat($new)->save());
            $this->groups->moveTo($old, $new);
            HeldPhoto::query()->where('chat_id', $old)->update(['chat_id' => $new]);
            OutboxMessage::query()->where(['chat_id' => $old, 'status' => OutboxStatus::Pending])->orderBy('id')->get()->each(
                fn (OutboxMessage $m) => $m->update(['chat_id' => $new, 'payload' => [...$m->payload, 'chat_id' => $new], 'next_attempt_at' => now()]));
            // The buttons of the open cards are in the old chat: they are written again in the new one.
            GroupCard::query()->whereIn('draft_id', OperationDraft::query()->whereIn('state', DraftState::open())->select('id'))
                ->whereHas('message', fn ($message) => $message->where('chat_id', $old))->update(['outbox_id' => null, 'shown' => null]);
            SendTelegramOutbox::dispatch()->afterCommit();
        });
    }

    private function resume(): void
    {
        DB::transaction(function (): void {
            $chat = $this->groups->get()->chat_id;
            if (! $this->groups->setStatus(TeamGroupStatus::Active)) {
                return;
            }
            OutboxMessage::query()->where(['chat_id' => $chat, 'status' => OutboxStatus::Pending])->update(['next_attempt_at' => now()]);
            $this->group->post(fn () => new Message('▶️ '.__('The bot works in this group again.')), $this->key('active'));
        });
    }

    private function tellAboutPrivacyMode(bool $readsAll): void
    {
        if ($readsAll) {
            Cache::forget(self::PRIVACY_TOLD);
        } elseif (Cache::add(self::PRIVACY_TOLD, true, now()->addDay())) {
            $this->tellLinker(fn () => __('The bot cannot read the messages of the team group. In @BotFather send /setprivacy, choose the bot and then Disable. Then remove the bot from the group and add it again.'));
        }
    }

    /** @param Closure(): string $text made in their language */
    private function tellLinker(Closure $text): void
    {
        $linker = $this->groups->get()->linkedBy;
        $link = $linker?->is_active === true ? $linker->telegramLink : null;
        $link ??= TelegramLink::query()->whereHas('user', fn ($user) => $user->where('is_active', true))->orderBy('id')->first();
        if ($link !== null) {
            $this->withLocale($link->user->locale, fn () => $this->outbox->send($link->telegram_user_id, new Message($text()), $this->key('told')));
        }
    }

    /**
     * How many users are in the group. All of them needn't be, so the number of links says nothing about strangers. Where
     * Telegram doesn't answer, a pause stays and nothing new is paused.
     */
    private function usersIn(int $chat): int
    {
        $isPaused = $this->groups->get()->status === TeamGroupStatus::Paused;
        $links = TelegramLink::query()->whereHas('user', fn ($user) => $user->where('is_active', true))->pluck('telegram_user_id');

        return $links->filter(function (int $user) use ($chat, $isPaused): bool {
            try {
                $member = (array) $this->telegram->call('getChatMember', ['chat_id' => $chat, 'user_id' => $user]);
            } catch (TelegramRequestFailed $e) {
                if ($e->isTemporary() || $e->status === 403 || $e->migratedTo !== null) {
                    throw $e;
                }

                return ! $isPaused && ! str_contains($e->description, 'user not found');
            }

            return ! in_array($member['status'] ?? null, ['left', 'kicked'], true) && ($member['is_member'] ?? true) === true;
        })->count();
    }

    /** Different every time: the same can happen again. */
    private function key(string $what): string
    {
        return "group:{$what}:".Str::ulid();
    }
}
