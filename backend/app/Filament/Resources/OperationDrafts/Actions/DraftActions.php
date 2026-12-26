<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts\Actions;

use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\Exceptions\CustomerNowRegistered;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Drafts\Intake\IntakeService;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\PostingService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Transactions;
use App\Filament\Resources\OperationDrafts\Schemas\DraftForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\MoneyFields;
use App\Presentation\DraftSummary;
use App\Presentation\DraftText;
use App\Support\Exceptions\UserFacingException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Cancel;

/** Finishes an operation that was started here or in Telegram (A-33). Each is hidden when it isn't possible. */
final class DraftActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        $version = fn (OperationDraft $record): array => ['version' => $record->version];

        return [
            self::confirm(),
            self::complete(),
            DomainAction::make('withoutReceipt', fn (ActorContext $actor, array $data, OperationDraft $record) => app(DraftService::class)->continueWithoutReceipt($actor, $record, $record->version))
                ->label(__('Without a receipt'))->color('gray')->requiresConfirmation()
                ->visible(fn (OperationDraft $record): bool => $record->isOpen() && $record->receipt_missing),
            DomainAction::make('chooseType', function (ActorContext $actor, array $data, OperationDraft $record): void {
                $read = app(IntakeService::class)->chooseType($actor, $record, DraftType::from($data['type']), (int) $data['version']);
                foreach ($read->problems as $problem) {
                    Notification::make()->warning()->title($problem->userMessage())->send();
                }
            })
                ->label(__('Choose the kind'))->color('gray')->fillForm($version)
                ->schema([
                    Fields::version(),
                    Select::make('type')->label(__('Kind of operation'))->required()->searchable()
                        ->options(fn (): array => collect(DraftType::cases())->mapWithKeys(fn (DraftType $t) => [$t->value => DraftText::type($t)])->all()),
                ])
                ->visible(fn (OperationDraft $record): bool => $record->isOpen() && ($record->type === null || $record->source_text !== null)),
            DomainAction::make('cancelDraft', fn (ActorContext $actor, array $data, OperationDraft $record) => app(DraftService::class)->cancel($actor, $record, $record->version))
                ->label(__('Cancel the operation'))->color('danger')->requiresConfirmation()
                ->modalDescription(__('Nothing of it will be saved, and it cannot be opened again.'))
                ->visible(fn (OperationDraft $record): bool => $record->isOpen()),
        ];
    }

    private static function complete(): Action
    {
        $at = null;

        return DomainAction::make('complete', function (ActorContext $actor, array $data, OperationDraft $record) use (&$at): void {
            DraftForm::save($actor, $record, $data, $at);
        }, function (UserFacingException $e) use (&$at): ?string {
            return $e instanceof StaleDraft ? null : $at;
        })
            ->label(__('Complete or change'))->color('gray')->modalSubmitActionLabel(__('Keep the answers'))
            ->fillForm(fn (OperationDraft $record): array => DraftForm::state($record))
            ->schema(fn (OperationDraft $record): array => DraftForm::fields($record))
            ->visible(fn (OperationDraft $record): bool => $record->isOpen() && $record->type !== null);
    }

    private static function confirm(): Action
    {
        return DomainAction::make('confirm', function (ActorContext $actor, array $data, OperationDraft $record): void {
            $drafts = app(DraftService::class);
            $accepted = array_filter([
                ($data['accept_duplicate'] ?? false) === true ? DraftWarning::PossibleDuplicate : null,
                ($data['accept_same_receipt'] ?? false) === true ? DraftWarning::ReceiptAlreadyUsed : null,
            ]);
            try {
                // Together: an operation that is refused is as it was, so the same window can be sent again.
                Transactions::run(function () use ($actor, $data, $record, $drafts, $accepted): void {
                    $version = (int) $data['version'];
                    foreach ($accepted as $warning) {
                        $version = $drafts->accept($actor, $record, $warning, $version)->version;
                    }
                    app(PostingService::class)->post($actor, $record->id, $version);
                });
            } catch (StaleDraft|CustomerNowRegistered $e) {
                $record->refresh();
                if ($record->isOpen()) {
                    $drafts->refresh($actor, $record);
                    $record->refresh();
                }
                Notification::make()->danger()->title($e->userMessage())->send();

                throw new Cancel; // the window shows what no longer holds
            }
        }, MoneyFields::ERRORS)
            ->label(__('Save operation'))
            ->fillForm(fn (OperationDraft $record): array => ['version' => $record->version])
            ->schema([
                Fields::version(),
                TextEntry::make('summary')->label(__('What will be saved'))->listWithLineBreaks()->state(fn (OperationDraft $record): array => self::summary($record)),
                MoneyFields::acceptDuplicate(),
                MoneyFields::confirmation('accept_same_receipt', __('Use the same receipt here too')),
            ])
            ->visible(fn (OperationDraft $record): bool => $record->state === DraftState::NeedsReview);
    }

    /** @return list<string> */
    public static function summary(OperationDraft $draft): array
    {
        $summary = app(DraftSummary::class);

        return $draft->type === null ? [] : [...array_map(fn (array $line) => trim("{$line['label']}: {$line['value']}"), $summary->lines($draft)), ...$summary->notices($draft)];
    }
}
