<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Telegram\Conversation\CallbackData;
use App\Telegram\Conversation\DraftAction;

final readonly class Button
{
    /** @param string $data codes and ids only, at most 64 bytes */
    public function __construct(public string $label, public string $data) {}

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
