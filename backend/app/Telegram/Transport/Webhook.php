<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use Carbon\CarbonImmutable;

/** The address of this server at Telegram. The address is a secret: never print or log it. */
final readonly class Webhook
{
    public function __construct(private TelegramClient $telegram, private BotCommands $commands) {}

    public static function hasLongSecrets(): bool
    {
        return array_all(['telegram.webhook_path', 'telegram.webhook_secret'],
            fn (string $key) => preg_match('/^[A-Za-z0-9_-]{32,256}$/D', config()->string($key)) === 1);
    }

    public static function hasHttps(): bool
    {
        return str_starts_with(config()->string('app.url'), 'https://');
    }

    public function url(): string
    {
        return rtrim(config()->string('app.url'), '/').route('telegram.webhook', ['path' => config()->string('telegram.webhook_path')], absolute: false);
    }

    public function set(): void
    {
        $this->telegram->call('setWebhook', [
            'url' => $this->url(),
            'secret_token' => config()->string('telegram.webhook_secret'),
            'allowed_updates' => TelegramUpdate::KINDS,
            'max_connections' => 5,
            'drop_pending_updates' => false,
        ]);
        $this->commands->publish();
    }

    public function remove(): void
    {
        $this->telegram->call('deleteWebhook', ['drop_pending_updates' => false]);
    }

    public function state(): WebhookState
    {
        $info = $this->telegram->call('getWebhookInfo');
        $info = is_array($info) ? $info : [];
        $url = (string) ($info['url'] ?? '');
        $errorAt = $info['last_error_date'] ?? null;

        return new WebhookState(
            $url !== '',
            config()->string('telegram.webhook_path') !== '' && $url === $this->url(),
            (int) ($info['pending_update_count'] ?? 0),
            is_int($errorAt) ? CarbonImmutable::createFromTimestamp($errorAt) : null,
            isset($info['last_error_message']) ? mb_substr((string) $info['last_error_message'], 0, 200) : null,
        );
    }
}
