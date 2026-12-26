<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts\Schemas;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftChoices;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\ReceiptService;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Transactions;
use App\Filament\Support\Fields;
use App\Presentation\DraftText;
use App\Presentation\Show;
use App\Support\Exceptions\UserFacingException;
use App\Support\Money;
use App\Support\Phone\PhoneNormalizer;
use App\Support\ShareFraction;
use App\Support\Text;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

/**
 * The questions of an operation as one form. Every field may stay empty: what is missing is asked later.
 * Only what someone changed is sent on, and FieldReader decides about it, as it does for the bot.
 */
final class DraftForm
{
    private const int MAX_OPTIONS = 50;

    private const string FILE = 'file';

    /** @return list<Field> */
    public static function fields(OperationDraft $draft): array
    {
        $given = $draft->given();
        $fields = [Hidden::make('version')->label(__('Version'))];
        foreach (self::questions($draft) as $field) {
            array_push($fields, ...self::inputs($draft, $field, $given));
        }
        if (app(DraftService::class)->acceptsReceipts($draft)) {
            $fields[] = FileUpload::make(self::FILE)->label(__('Receipt (photo or PDF)'))->columnSpanFull()->storeFiles(false)
                ->acceptedFileTypes(array_keys(ReceiptService::TYPES))->maxSize(intdiv(ReceiptService::MAX_BYTES, 1024));
        }

        return $fields;
    }

    /** @return array<string, mixed> what the form shows before anyone changes it */
    public static function state(OperationDraft $draft): array
    {
        $given = $draft->given();
        $state = ['version' => $draft->version];
        foreach (self::questions($draft) as $field) {
            $state = [...$state, ...self::stateOf($field, $given)];
        }

        return $state;
    }

    /**
     * Saves all changes or none.
     *
     * @param  array<string, mixed>  $data
     * @param  string|null  $at  the input that is being read, for the message when it is refused
     */
    public static function save(ActorContext $actor, OperationDraft $draft, array $data, ?string &$at): OperationDraft
    {
        $drafts = app(DraftService::class);
        $before = self::state($draft);

        return Transactions::run(function () use ($actor, $draft, $data, $drafts, $before, &$at): OperationDraft {
            $version = (int) $data['version'];
            $given = $draft->given();
            foreach (self::questions($draft) as $field) {
                $names = array_keys(self::stateOf($field, $given));
                $new = array_intersect_key($data, array_flip($names));
                if (self::comparable($new) === self::comparable(array_intersect_key($before, $new))) {
                    continue;
                }
                $answer = self::answer($field, $new);
                if ($answer === null && $field->required) {
                    continue; // emptied, and still needed: the old answer stays
                }
                $at = $field->name;
                try {
                    $draft = $drafts->answer($actor, $draft, [$field->name => $answer], $version);
                } catch (UserFacingException $e) {
                    $at = self::inputOf($field, $new, $e);
                    throw $e;
                }
                $version = $draft->version;
            }
            $file = $data[self::FILE] ?? null;
            if ($file instanceof UploadedFile) {
                $at = self::FILE;
                $draft = $drafts->addReceipt($actor, $draft, app(ReceiptService::class)->store($actor, $file->getRealPath()));
            }

            return $draft;
        });
    }

    /** @return list<DraftField> */
    private static function questions(OperationDraft $draft): array
    {
        return array_values(array_filter(app(DraftService::class)->fieldsOf($draft), fn (DraftField $f) => $f->kind !== FieldKind::File));
    }

    /** @return list<Field> */
    private static function inputs(OperationDraft $draft, DraftField $field, Answers $given): array
    {
        $name = $field->name;
        $label = DraftText::label($draft->type, $name);
        if ($field->kind === FieldKind::Customer) {
            return self::customer($field, $label, $given);
        }
        $input = match ($field->kind) {
            FieldKind::Phone => Fields::phone($name, $label),
            FieldKind::Name => TextInput::make($name)->label($label)->maxLength($field->option('max') ?? CustomerService::MAX_NAME),
            FieldKind::Text, FieldKind::Reason => Textarea::make($name)->label($label)->rows(2)->maxLength($field->option('max') ?? Text::MAX_NOTES),
            FieldKind::Money, FieldKind::MoneyOrZero, FieldKind::Weight => Fields::number($name, $label),
            FieldKind::Count => TextInput::make($name)->label($label)->inputMode('numeric')->maxLength(20),
            FieldKind::Date => DatePicker::make($name)->label($label),
            FieldKind::Share => self::select($name, $label, fn (): array => collect(ShareFraction::allValid())->mapWithKeys(fn (ShareFraction $s) => [$s->units() => Show::share($s)])->all()),
            FieldKind::YesNo => self::select($name, $label, fn (): array => ['1' => __('Yes'), '0' => __('No')]),
            FieldKind::Lines => self::lines($field, $label, $given),
            default => self::choice($field, $label, $given),
        };
        $inputs = [$input->markAsRequired($field->required)];
        if ($field->kind === FieldKind::FarmOwner) {
            $inputs[] = TextInput::make("{$name}_name")->label(__('Or the name of a new farm owner'))->maxLength(CustomerService::MAX_NAME);
        }
        if ($field->kind === FieldKind::Lines) {
            $inputs[] = Checkbox::make("{$name}_none")->live()
                ->label($field->option('farm') === null ? __('Keep it as credit') : __('On no order'));
        }
        if ($field->option('clearable') === true) {
            $inputs[] = Checkbox::make("{$name}_clear")->label(__('Remove the value'));
        }

        return $inputs;
    }

    /** @return list<Field> */
    private static function customer(DraftField $field, string $label, Answers $given): array
    {
        $name = $field->name;
        $existing = Fields::customer($name)->label($label)->markAsRequired($field->required);
        if ($field->option('existing') === true) {
            return [$existing];
        }
        $hasTwo = count($given->customer($name)->phones ?? []) > 1;

        return [
            $existing,
            TextInput::make("{$name}_name")->label(__('Or the name of a new customer'))->maxLength(CustomerService::MAX_NAME),
            Fields::phone("{$name}_phone", __('Mobile number of the new customer')),
            ...($hasTwo ? [Fields::phone("{$name}_phone2", __('Second mobile number')), Checkbox::make("{$name}_both")->label(__('Both numbers belong to this customer'))] : []),
        ];
    }

    private static function lines(DraftField $field, string $label, Answers $given): Repeater
    {
        return Repeater::make($field->name)->label($label)->columnSpanFull()->columns(2)->defaultItems(0)
            ->hidden(fn (Get $get): bool => (bool) $get("{$field->name}_none"))
            ->addActionLabel(__('Add a line'))
            ->schema([
                self::choice(new DraftField('target', FieldKind::Lines, options: $field->options), __('What it pays for'), $given),
                Fields::number('amount', __('Amount'))->helperText(__('Empty: what the others leave')),
            ]);
    }

    /** Records and fixed values. Long lists are searched on the server. */
    private static function choice(DraftField $field, string $label, Answers $given): Select
    {
        $isLong = in_array($field->kind, [FieldKind::Reservation, FieldKind::Transaction, FieldKind::Allocation], true)
            || (in_array($field->kind, [FieldKind::Target, FieldKind::Lines], true) && $field->option('farm') === null);
        $labels = function (?string $search = null) use ($field, $given, $isLong): array {
            $byTransaction = $search !== null && in_array($field->kind, [FieldKind::Transaction, FieldKind::Allocation], true);
            $choices = app(DraftChoices::class)->for($field, $given, $byTransaction ? null : $search);
            if ($choices instanceof Builder) {
                $byTransaction ? self::searchTransactions($choices, $field->kind, (string) $search) : null;
                $choices = $choices->when($isLong, fn (Builder $q) => $q->limit(self::MAX_OPTIONS))->get()->all();
            }

            return collect($choices)->mapWithKeys(fn (mixed $c) => [self::key($field, $c) => DraftText::choice($c)])->all();
        };
        $none = $field->option('none') === true ? ['0' => __('Credit of the customer')] : [];
        $select = self::select($field->name, $label, fn (): array => $none + $labels());

        return ! $isLong ? $select : $select
            ->searchPrompt(fn (): string => __('Name, number or reference'))
            ->getSearchResultsUsing(fn (string $search): array => $labels($search))
            ->getOptionLabelUsing(fn (mixed $value): ?string => $none[(string) $value] ?? self::labelOf($field, (string) $value));
    }

    /** @param Builder<covariant Model> $choices */
    private static function searchTransactions(Builder $choices, FieldKind $kind, string $search): void
    {
        $found = FinancialTransaction::query()->select('id');
        $byReference = FinancialTransaction::findByReference($search);
        $byReference === null
            ? $found->where(fn ($q) => $q->whereIn('customer_id', Customer::query()->matching($search)->select('id'))->orWhereRelation('farm', 'name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            : $found->whereKey($byReference->id);
        $choices->whereIn($kind === FieldKind::Allocation ? 'transaction_id' : 'id', $found);
    }

    private static function labelOf(DraftField $field, string $value): ?string
    {
        $parts = explode(':', $value);
        $id = (int) end($parts);
        $class = match (true) {
            $parts[0] === 'order' => FarmOrder::class,
            $parts[0] === 'installment' => FarmInstallment::class,
            count($parts) === 2, $field->kind === FieldKind::Reservation => Reservation::class,
            $field->kind === FieldKind::Transaction => FinancialTransaction::class,
            default => PaymentAllocation::class,
        };
        $record = $class::query()->find($id);

        return $record === null ? null : DraftText::choice($record);
    }

    /** @param Closure(): array<int|string, string> $options */
    private static function select(string $name, string $label, Closure $options): Select
    {
        return Select::make($name)->label($label)->searchable()->options($options);
    }

    private static function key(DraftField $field, mixed $choice): int|string
    {
        return match (true) {
            $choice instanceof PaymentMethod, $choice instanceof OutflowCategory => $choice->value,
            in_array($field->kind, [FieldKind::Target, FieldKind::Lines], true) => self::targetKey(Answers::ofTarget($choice)),
            default => $choice->getKey(),
        };
    }

    /** @param array<string, mixed> $target {reservation}, {order} or {installment}: id */
    private static function targetKey(array $target): string
    {
        $kind = (string) array_key_first(array_diff_key($target, ['amount' => 1]));

        return "{$kind}:{$target[$kind]}";
    }

    /** @return array<string, int> */
    private static function target(string $key): array
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');

        return [$kind => (int) $id];
    }

    /** @return array<string, mixed> the state of every input of one field */
    private static function stateOf(DraftField $field, Answers $given): array
    {
        $name = $field->name;
        $value = $given->isCleared($name) ? null : $given->value($name);
        $state = match (true) {
            $field->kind === FieldKind::Customer => self::customerState($field, $given),
            $field->kind === FieldKind::FarmOwner => [$name => is_array($value) ? $value['id'] ?? null : null, "{$name}_name" => is_array($value) ? $value['name'] ?? null : null],
            $field->kind === FieldKind::Lines && ($value ?? []) === [] => [$name => [], "{$name}_none" => $value === []],
            $value === null => [$name => null],
            $field->kind === FieldKind::Phone => [$name => PhoneNormalizer::toLocal((string) $value)],
            $field->kind === FieldKind::Money, $field->kind === FieldKind::MoneyOrZero => [$name => $given->money($name)?->format()],
            $field->kind === FieldKind::Weight => [$name => $given->weight($name)?->toDecimalString()],
            $field->kind === FieldKind::YesNo => [$name => $value === true ? '1' : '0'],
            $field->kind === FieldKind::Target => [$name => self::targetKey($value)],
            $field->kind === FieldKind::Lines => [$name => array_map(fn (array $line) => [
                'target' => self::targetKey($line),
                'amount' => $line['amount'] === null ? null : Money::fromPiasters($line['amount'])->format(),
            ], $value), "{$name}_none" => false],
            default => [$name => $value],
        };

        return $field->option('clearable') === true ? [...$state, "{$name}_clear" => $given->isCleared($name)] : $state;
    }

    /** @return array<string, mixed> */
    private static function customerState(DraftField $field, Answers $given): array
    {
        $name = $field->name;
        $answer = $given->customer($name);
        if ($field->option('existing') === true) {
            return [$name => $answer?->id];
        }
        $phones = array_map(PhoneNormalizer::toLocal(...), $answer->phones ?? []);

        return [
            $name => $answer?->id,
            "{$name}_name" => $answer?->isNew() === true ? $answer->name : null,
            "{$name}_phone" => $phones[0] ?? null,
            ...(count($phones) > 1 ? ["{$name}_phone2" => $phones[1], "{$name}_both" => $answer?->both] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  the inputs of this field
     * @return mixed what FieldReader takes; null when nothing was filled in
     */
    private static function answer(DraftField $field, array $data): mixed
    {
        $name = $field->name;
        $value = $data[$name] ?? null;
        if (($data["{$name}_clear"] ?? false) === true) {
            return Answers::CLEAR;
        }
        if ($field->kind === FieldKind::Customer) {
            $phones = array_values(array_filter([$data["{$name}_phone"] ?? null, $data["{$name}_phone2"] ?? null], filled(...)));
            $new = $data["{$name}_name"] ?? null;

            return match (true) {
                filled($value) => (int) $value,
                $phones !== [] => ['phones' => $phones, 'name' => $new, 'both' => $data["{$name}_both"] ?? false],
                default => blank($new) ? null : $new,
            };
        }
        if ($field->kind === FieldKind::FarmOwner && blank($value)) {
            return blank($data["{$name}_name"] ?? null) ? null : ['name' => $data["{$name}_name"]];
        }
        if ($field->kind === FieldKind::Lines) {
            // No line and no decision is no answer.
            return blank($value) && ($data["{$name}_none"] ?? false) !== true ? null : array_map(fn (array $row) => [...self::target((string) ($row['target'] ?? '')), 'amount' => blank($row['amount'] ?? null) ? null : (string) $row['amount']], array_values($value ?? []));
        }
        if ($value === null || $value === '') {
            return null;
        }

        return match (true) {
            $field->kind === FieldKind::YesNo => (string) $value === '1',
            $field->kind === FieldKind::Target => self::target((string) $value),
            $field->kind === FieldKind::Date => substr((string) $value, 0, 10),
            $field->kind === FieldKind::Share, $field->kind === FieldKind::FarmOwner, $field->kind->isRecord() => (int) $value,
            default => (string) $value,
        };
    }

    /**
     * The input to mark when an answer is refused.
     *
     * @param  array<string, mixed>  $data
     */
    private static function inputOf(DraftField $field, array $data, UserFacingException $e): string
    {
        $name = $field->name;
        $isText = in_array($e->errorCode(), ['blank_value', 'text_too_long'], true);

        return match (true) {
            $field->kind === FieldKind::Customer && blank($data[$name] ?? null) && array_key_exists("{$name}_name", $data) => $isText ? "{$name}_name" : "{$name}_phone",
            $field->kind === FieldKind::FarmOwner && blank($data[$name] ?? null) => "{$name}_name",
            default => $name,
        };
    }

    /** An input that comes back as text is still the same answer. */
    private static function comparable(mixed $state): mixed
    {
        if (is_array($state)) {
            $state = array_map(self::comparable(...), $state);
            if (array_all(array_keys($state), fn (int|string $k) => is_int($k) || preg_match('/^[0-9a-f-]{36}$/D', $k) === 1)) {
                return array_values($state); // rows of a repeater have random keys
            }
            ksort($state);

            return $state;
        }

        return is_bool($state) ? ($state ? '1' : '') : (string) $state;
    }
}
