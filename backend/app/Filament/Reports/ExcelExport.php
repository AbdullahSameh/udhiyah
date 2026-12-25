<?php

declare(strict_types=1);

namespace App\Filament\Reports;

use App\Domain\Pricing\ChargeResult;
use App\Domain\Shared\BusinessDate;
use App\Filament\Support\Show;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The only way data leaves the panel: an .xlsx file (D-32). It is written while it is sent and never kept. */
final class ExcelExport
{
    private const string AMOUNT_FORMAT = '#,##0.00';

    /** Excel allows no longer sheet names. */
    private const int MAX_SHEET_NAME = 31;

    /** @param list<ReportTable> $tables one sheet each */
    public static function download(string $name, array $tables): StreamedResponse
    {
        $rightToLeft = app()->getLocale() === 'ar';

        return response()->streamDownload(function () use ($tables, $rightToLeft): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            foreach ($tables as $index => $table) {
                $sheet = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName(Str::limit($table->title, self::MAX_SHEET_NAME, ''));
                $sheet->setSheetView(new SheetView(rightToLeft: $rightToLeft, freezeRow: 2));
                $sheet->setColumnWidthForRange(20, 1, max(count($table->columns), 1));

                $writer->addRow(new Row(array_map(fn (ReportColumn $column) => self::cell($column->label, bold: true), $table->columns)));
                foreach ($table->rows as $row) {
                    $writer->addRow(self::row($table, $row));
                }
                if ($table->totals !== null) {
                    $writer->addRow(self::row($table, $table->totals, bold: true));
                }
                if ($table->note !== null) {
                    $writer->addRow(new Row([self::cell($table->note)]));
                }
            }
            $writer->close();
        }, "udhiyah-{$name}-".BusinessDate::today()->toDateString().'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * A button for a list. It exports every row the filters and the search leave, in the order on screen.
     *
     * @template T of Model
     *
     * @param  Closure(Collection<int, T>): ReportTable  $table
     */
    public static function tableAction(string $name, Closure $table): Action
    {
        return self::button()->action(function (HasTable $livewire) use ($name, $table): StreamedResponse {
            /** @var Collection<int, T> $records */
            $records = $livewire->getTableQueryForExport()->get();

            return self::download($name, [$table($records)]);
        });
    }

    public static function button(): Action
    {
        return Action::make('export')->label(__('Export to Excel'))->icon(Heroicon::OutlinedArrowDownTray)->color('gray');
    }

    /** @param array<string, Money|ChargeResult|int|string|null> $values */
    private static function row(ReportTable $table, array $values, bool $bold = false): Row
    {
        return new Row(array_map(fn (ReportColumn $column) => self::cell($values[$column->key] ?? null, $bold), $table->columns));
    }

    /** Text is never read as a formula: names and notes come from people. */
    private static function cell(Money|ChargeResult|int|string|null $value, bool $bold = false): Cell
    {
        if ($value instanceof ChargeResult) {
            $value = $value->amount ?? Show::shortCharge($value);
        }

        return $value instanceof Money
            ? Cell::fromValue($value->piasters / 100, new Style(fontBold: $bold, format: self::AMOUNT_FORMAT))
            : Cell::fromValue($value, new Style(fontBold: $bold), detectFormulas: false);
    }
}
