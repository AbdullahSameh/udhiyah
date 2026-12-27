<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Telegram\Conversation\CallbackData;
use App\Telegram\Conversation\DraftAction;

final readonly class Button
{
    /**
     * @param  string  $data  codes and ids only, at most 64 bytes
     * @param  string|null  $url  opens a link instead of pressing something
     */
    public function __construct(public string $label, public string $data, public ?string $url = null) {}

    /** Null when there is no address to open. */
    public static function link(string $label, ?string $url): ?self
    {
        return $url === null ? null : new self($label, '', $url);
    }

    /** @return array{text: string, url?: string, callback_data?: string} */
    public function toParams(): array
    {
        return ['text' => $this->label, ...($this->url === null ? ['callback_data' => $this->data] : ['url' => $this->url])];
    }

    public static function open(string $label, ScreenCode $screen, int $id = 0, int $page = 0): self
    {
        return new self($label, CallbackData::screen($screen, $id, $page)->encode());
    }

    /** Starts an operation. Nothing changes until it is confirmed. */
    public static function start(string $label, DraftType $type, string $field = '', string|int $value = ''): self
    {
        return new self($label, CallbackData::start($type, $field, $value)->encode());
    }

    public static function draft(string $label, DraftAction $action, OperationDraft $draft, string $argument = ''): self
    {
        return new self($label, CallbackData::draft($action, $draft, $argument)->encode());
    }

    public static function menu(): self
    {
        return self::open(__('Menu'), ScreenCode::Menu);
    }
}
