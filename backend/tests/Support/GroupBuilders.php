<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\PaymentService;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Shared\ActorContext;
use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupService;
use App\Models\User;
use App\Telegram\Group\AnnounceOperations;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxOperation;
use App\Telegram\Transport\TelegramClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const TEAM_CHAT = -1001234567;

/** Links the team group through the bot, as the first of these users would. */
function teamGroup(User ...$members): TeamGroup
{
    $code = app(TeamGroupService::class)->issueCode(ActorContext::panel($members[0]));
    saysInGroup($members[0], "/start@udhiyah_test_bot {$code}");

    return app(TeamGroupService::class)->get();
}

/** @param array<string, mixed> $message */
function saysInGroup(User $u, string $text, array $message = [], int $chat = TEAM_CHAT): void
{
    receive(groupUpdate($u->telegramLink->telegram_user_id, $text, $message, $chat));
}

/** @return array<string, mixed> */
function groupUpdate(int $from, string $text, array $message = [], int $chat = TEAM_CHAT): array
{
    return messageUpdate(nextUpdateId(), $text, $from, $message, ['id' => $chat, 'type' => 'supergroup', 'title' => 'فريق الأضاحي']);
}

/** @return Collection<int, OutboxMessage> new messages in the group, without edits */
function sentToGroup(): Collection
{
    return OutboxMessage::query()->where(['chat_id' => TEAM_CHAT, 'operation' => OutboxOperation::Send])->orderBy('id')->get();
}

/** The newest message in the group, as it looks now. */
function lastInGroup(): OutboxMessage
{
    return OutboxMessage::query()->where('chat_id', TEAM_CHAT)
        ->whereIn('operation', [OutboxOperation::Send, OutboxOperation::Edit])->orderByDesc('id')->firstOrFail();
}

/** @return array<string, string> what a button of the newest message in the group sends or opens, by label */
function groupButtons(): array
{
    return collect(lastInGroup()->payload['reply_markup']['inline_keyboard'] ?? [])->flatten(1)
        ->mapWithKeys(fn (array $b) => [$b['text'] => $b['callback_data'] ?? $b['url']])->all();
}

/** A test runs in one transaction. This gives what $save does its own operation number, as its own transaction would. */
function separately(Closure $save): mixed
{
    DB::select("SELECT set_config('udhiyah.operation', '', true)");

    return $save();
}

/** What the worker does every 10 seconds. */
function announce(): void
{
    app()->call([new AnnounceOperations, 'handle']);
}

/** @return list<string> the texts posted in the group after the welcome message */
function groupTexts(): array
{
    return sentToGroup()->skip(1)->map(fn (OutboxMessage $m) => $m->payload['text'])->values()->all();
}

/** Links the team group without a message. */
function linkTeamGroup(User $u): TeamGroup
{
    $service = app(TeamGroupService::class);

    return $service->link($service->issueCode(ActorContext::panel($u)), ActorContext::panel($u), TEAM_CHAT, 'فريق الأضاحي');
}

/** A reply to a message of the bot in the group: the newest one, or this one. */
function repliesInGroup(User $u, string $text, ?OutboxMessage $to = null, array $message = []): void
{
    saysInGroup($u, $text, ['reply_to_message' => ['message_id' => groupMessageId($to ?? lastInGroup()), 'from' => ['id' => app(TelegramClient::class)->botId(), 'is_bot' => true], 'text' => 'النص القديم'], ...$message]);
}

/** Telegram's id of a message of the bot. */
function groupMessageId(OutboxMessage $message): int
{
    return $message->payload['message_id'] ?? $message->telegram_message_id ?? 1;
}

/** Sends a photo to the group. Without contents Telegram fails to deliver it. */
function sendsPhotoInGroup(User $u, ?string $contents = null, ?string $caption = null, ?string $album = null, ?OutboxMessage $replyTo = null): void
{
    $fileId = 'file'.nextUpdateId();
    if ($contents !== null) {
        Cache::put("telegram-file:{$fileId}", base64_encode($contents));
    }
    $message = [
        'photo' => [['file_id' => 'small', 'width' => 90, 'height' => 90], ['file_id' => $fileId, 'width' => 900, 'height' => 900]],
        ...($caption === null ? [] : ['caption' => $caption]),
        ...($album === null ? [] : ['media_group_id' => $album]),
    ];
    $replyTo === null ? saysInGroup($u, '', $message) : repliesInGroup($u, '', $replyTo, $message);
}

/** Presses the button of the newest message in the group whose label is or contains this. */
function tapsInGroup(User $u, string $label): void
{
    $buttons = groupButtons();
    $match = isset($buttons[$label]) ? $label : array_find(array_keys($buttons), fn ($text) => str_contains((string) $text, $label));
    if ($match === null) {
        throw new RuntimeException("No button [{$label}]. There are: ".implode(' | ', array_keys($buttons))."\n".lastInGroup()->payload['text']);
    }
    pressesInGroup($u->telegramLink->telegram_user_id, $buttons[$match]);
}

/** Sends the data of a button on a message in the group: the newest one, or this one. */
function pressesInGroup(int $from, string $data, ?OutboxMessage $on = null): void
{
    $id = nextUpdateId();
    receive(['update_id' => $id, 'callback_query' => [
        'id' => "press-{$id}",
        'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'سامح'],
        'message' => ['message_id' => groupMessageId($on ?? lastInGroup()), 'chat' => ['id' => TEAM_CHAT, 'type' => 'supergroup'], 'date' => now()->timestamp, 'text' => 'نص البطاقة'],
        'data' => $data,
    ]]);
}

/** What the last press in the group was answered with, if it was more than nothing. */
function groupNotice(): ?string
{
    return OutboxMessage::query()->where(['chat_id' => TEAM_CHAT, 'operation' => OutboxOperation::Answer])->orderByDesc('id')->first()?->payload['text'] ?? null;
}

/** The newest message in the group, without the marks around names. */
function groupText(): string
{
    return (string) preg_replace('/[\x{2066}-\x{2069}\x{200E}\x{200F}]/u', '', lastInGroup()->payload['text']);
}

/** A cash payment entered in the panel by this user. */
function payAs(User $u, Reservation|Customer $for, string $egp, ?string $on = null): FinancialTransaction
{
    $payer = $for instanceof Reservation ? $for->customer : $for;

    return app(PaymentService::class)->postCustomerPayment(ActorContext::panel($u),
        new CustomerPaymentData(Season::query()->where('is_current', true)->sole(), $payer, move($egp, on: $on), $for instanceof Reservation ? lines([[$for, $egp]]) : []), (string) Str::uuid(), true);
}
