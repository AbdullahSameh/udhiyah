<?php

declare(strict_types=1);

use App\Domain\Seasons\Season;
use App\Domain\Users\TelegramLink;
use App\Domain\Users\TelegramLinkService;
use App\Domain\Users\UserService;
use App\Models\User;
use App\Telegram\Conversation\UpdateHandler;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxOperation;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/** An update with a text message in a private chat, as Telegram sends it. */
function messageUpdate(int $updateId, string $text, int $from = 1001, array $message = [], ?array $chat = null): array
{
    return ['update_id' => $updateId, 'message' => [
        'message_id' => $updateId,
        'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'سامح'],
        'chat' => $chat ?? ['id' => $from, 'type' => 'private'],
        'date' => now()->timestamp,
        ...($text === '' ? [] : ['text' => $text]),
        ...$message,
    ]];
}

/** Sends an update to the webhook, with the right path and secret unless others are given. */
function postUpdate(array $update, ?string $path = null, ?string $secret = null): TestResponse
{
    return test()->postJson('/telegram/webhook/'.($path ?? config('telegram.webhook_path')), $update,
        ['X-Telegram-Bot-Api-Secret-Token' => $secret ?? (string) config('telegram.webhook_secret')]);
}

/**
 * Replaces what the bot does with an update.
 *
 * @param  Closure(TelegramUpdate): mixed  $handle
 */
function handleWith(Closure $handle): void
{
    app()->instance(UpdateHandler::class, new class($handle) extends UpdateHandler
    {
        public function __construct(private readonly Closure $do) {}

        public function handle(TelegramUpdate $update, ?string $file = null): void
        {
            ($this->do)($update);
        }

        public function prepare(TelegramUpdate $update): ?string
        {
            return null;
        }
    });
}

/** Telegram accepts everything, numbers the messages it gets and gives back the files of sendsPhoto(). */
function fakeTelegram(): void
{
    $id = 1000;
    Http::fake(['https://api.telegram.org/*' => function (Request $request) use (&$id) {
        $url = $request->url();

        return match (true) {
            str_ends_with($url, '/getFile') => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/'.$request['file_id']]]),
            str_contains($url, '/file/bot') => Cache::has('telegram-file:'.basename($url)) ? Http::response(base64_decode((string) Cache::get('telegram-file:'.basename($url)))) : Http::response('', 500),
            str_ends_with($url, '/getMe') => Http::response(['ok' => true, 'result' => ['id' => 1, 'can_read_all_group_messages' => ! Cache::has('telegram-privacy')]]),
            str_ends_with($url, '/getChatMember') => Cache::has('telegram-member-error') ? Http::response(['ok' => false, 'description' => Cache::get('telegram-member-error')], 400)
                : Http::response(['ok' => true, 'result' => ['status' => in_array($request['user_id'], Cache::get('telegram-absent', []), true) ? 'left' : 'member']]),
            str_ends_with($url, '/getChatMemberCount') => Cache::has('telegram-members-error') ? Http::response(['ok' => false, 'description' => Cache::get('telegram-members-error')], str_contains(Cache::get('telegram-members-error'), 'Forbidden') ? 403 : 502)
                : Http::response(['ok' => true, 'result' => Cache::get('telegram-members') ?? TelegramLink::count() + 1]),
            Cache::has('telegram-refuses') && $request['chat_id'] === TEAM_CHAT => Http::response(Cache::get('telegram-refuses'), Cache::get('telegram-refuses')['error_code']),
            str_ends_with($url, '/editMessageText') => Http::response(['ok' => true, 'result' => ['message_id' => $request['message_id']]]),
            default => Http::response(['ok' => true, 'result' => ['message_id' => ++$id]]),
        };
    }]);
}

function nextUpdateId(): int
{
    return (int) TelegramUpdate::max('update_id') + 1;
}

/** Stores an update and, as the queue runs at once in tests, handles it. */
function receive(array $update): void
{
    // Every update is its own transaction outside of tests.
    separately(fn () => app(UpdateStore::class)->store($update));
}

function strangerSays(int $telegramUserId, string $text): void
{
    receive(messageUpdate(nextUpdateId(), $text, $telegramUserId));
}

/** A user whose Telegram account is linked. */
function linkedUser(string $locale = 'ar'): User
{
    $u = user();
    $service = app(TelegramLinkService::class);
    $service->link($service->issueCode(actor($u), $u), 5000 + $u->id, $u->name);
    app(UserService::class)->setLocale(actor($u), $u, $locale);

    return $u->refresh();
}

/** The open season the bot works in. */
function currentSeason(?string $priceEgp = null, ?string $feeEgp = null): Season
{
    return tap(season(priceEgp: $priceEgp, feeEgp: $feeEgp), fn (Season $s) => expect($s->is_current)->toBeTrue());
}

/** @param array<string, mixed> $message */
function says(User $u, string $text, array $message = []): void
{
    receive(messageUpdate(nextUpdateId(), $text, $u->telegramLink->telegram_user_id, $message));
}

/** The newest message in the chat of a user, as it looks now. */
function lastOutbox(User $u): OutboxMessage
{
    return OutboxMessage::query()->where('chat_id', $u->telegramLink->telegram_user_id)
        ->whereIn('operation', [OutboxOperation::Send, OutboxOperation::Edit])->orderByDesc('id')->firstOrFail();
}

function lastMessage(User $u): string
{
    return lastOutbox($u)->payload['text'];
}

/** What the bot answered to the last press, if it said something. */
function lastNotice(User $u): ?string
{
    return OutboxMessage::query()->where(['chat_id' => $u->telegramLink->telegram_user_id, 'operation' => OutboxOperation::Answer])->orderByDesc('id')->first()?->payload['text'] ?? null;
}

/** @return array<string, string> data by label */
function buttons(User $u): array
{
    return collect(lastOutbox($u)->payload['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->pluck('callback_data', 'text')->all();
}

/** @return list<string> */
function lastButtons(User $u): array
{
    return array_keys(buttons($u));
}

/** Presses the button that has this label or, if there is none, the first one whose label contains it. */
function taps(User $u, string $label): void
{
    $buttons = buttons($u);
    $match = isset($buttons[$label]) ? $label : array_find(array_keys($buttons), fn ($text) => str_contains((string) $text, $label));
    if ($match === null) {
        throw new RuntimeException("No button [{$label}]. There are: ".implode(' | ', array_keys($buttons))."\n".lastMessage($u));
    }
    presses($u, $buttons[$match]);
}

/** Sends the data of a button, also one that isn't there. */
function presses(User $u, string $data): void
{
    $from = $u->telegramLink->telegram_user_id;
    $last = OutboxMessage::query()->where('chat_id', $from)->whereIn('operation', [OutboxOperation::Send, OutboxOperation::Edit])->orderByDesc('id')->first();
    $id = nextUpdateId();
    receive(['update_id' => $id, 'callback_query' => [
        'id' => "press-{$id}",
        'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'سامح'],
        'message' => ['message_id' => $last->payload['message_id'] ?? $last->telegram_message_id ?? 1, 'chat' => ['id' => $from, 'type' => 'private'], 'date' => now()->timestamp],
        'data' => $data,
    ]]);
}

/** Sends a photo. Without contents Telegram fails to deliver it. */
function sendsPhoto(User $u, ?string $contents = null, ?string $caption = null, ?string $album = null): void
{
    $fileId = 'file'.nextUpdateId();
    if ($contents !== null) {
        Cache::put("telegram-file:{$fileId}", base64_encode($contents));
    }
    says($u, '', [
        'photo' => [['file_id' => 'small', 'width' => 90, 'height' => 90], ['file_id' => $fileId, 'width' => 900, 'height' => 900]],
        ...($caption === null ? [] : ['caption' => $caption]),
        ...($album === null ? [] : ['media_group_id' => $album]),
    ]);
}
