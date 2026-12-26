<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Telegram\Screens\ScreenCode;
use LogicException;

/** The data of a button: codes and ids only. It says what was pressed; whether that is possible is checked again. */
final readonly class CallbackData
{
    private const int MAX_BYTES = 64;

    private const string FORMAT = '1';

    private function __construct(
        public CallbackKind $kind,
        public ?DraftAction $action = null,
        public ?ScreenCode $screen = null,
        public ?DraftType $type = null,
        public int $id = 0,
        public int $version = 0,
        public int $page = 0,
        /** "field:value" of an answer, or the only value there is */
        public string $argument = '',
        public string $field = '',
    ) {}

    public static function draft(DraftAction $action, OperationDraft $draft, string $argument = ''): self
    {
        return new self(CallbackKind::Draft, action: $action, id: $draft->id, version: $draft->version, argument: $argument);
    }

    public static function screen(ScreenCode $screen, int $id = 0, int $page = 0): self
    {
        return new self(CallbackKind::Screen, screen: $screen, id: $id, page: $page);
    }

    /** Starts an operation with one answer. */
    public static function start(DraftType $type, string $field = '', string|int $value = ''): self
    {
        return new self(CallbackKind::Start, type: $type, field: $field, argument: (string) $value);
    }

    public static function language(string $locale): self
    {
        return new self(CallbackKind::Language, argument: $locale);
    }

    public function encode(): string
    {
        $data = implode('|', [self::FORMAT, $this->kind->value, ...match ($this->kind) {
            CallbackKind::Draft => [$this->action?->value, $this->id, $this->version, $this->argument],
            CallbackKind::Screen => [$this->screen?->value, $this->id, $this->page],
            CallbackKind::Start => [$this->type?->value, $this->field, $this->argument],
            CallbackKind::Language => [$this->argument],
        }]);

        return strlen($data) <= self::MAX_BYTES ? $data : throw new LogicException('Telegram accepts 64 bytes at most for a button.');
    }

    /** Null for anything the bot didn't write. */
    public static function decode(string $data): ?self
    {
        if (strlen($data) > self::MAX_BYTES || preg_match('/^1(?:\|[\w:.\-]*)+$/D', $data) !== 1) {
            return null;
        }
        $parts = explode('|', $data);
        $numbers = fn (int ...$at): bool => array_all($at, fn (int $i) => preg_match('/^\d{1,17}$/D', $parts[$i]) === 1);

        $read = match (true) {
            $parts[1] === 'd' && count($parts) === 6 && $numbers(3, 4) => ($action = DraftAction::tryFrom($parts[2])) === null ? null
                : new self(CallbackKind::Draft, action: $action, id: (int) $parts[3], version: (int) $parts[4], argument: $parts[5]),
            $parts[1] === 's' && count($parts) === 5 && $numbers(3, 4) => ($screen = ScreenCode::tryFrom($parts[2])) === null ? null
                : self::screen($screen, (int) $parts[3], (int) $parts[4]),
            $parts[1] === 'n' && count($parts) === 5 => ($type = DraftType::tryFrom($parts[2])) === null ? null : self::start($type, $parts[3], $parts[4]),
            $parts[1] === 'l' && in_array($parts[2] ?? '', ['ar', 'en'], true) && count($parts) === 3 => self::language($parts[2]),
            default => null,
        };

        return $read;
    }
}
