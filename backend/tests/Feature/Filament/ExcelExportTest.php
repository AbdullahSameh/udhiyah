<?php

declare(strict_types=1);

use App\Domain\Finance\OutflowCategory;
use App\Filament\Pages\Reports\CashFlowPage;
use App\Filament\Pages\Reports\CustomerBalancesPage;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Reservations\Pages\ListReservations;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportTesting\Testable;
use OpenSpout\Common\Entity\Cell\NumericCell;

use function Pest\Livewire\livewire;

/** The first sheet as it is stored in the file. */
function sheetXml(Testable $component): string
{
    $zip = new ZipArchive;
    $zip->open(temporaryFile(base64_decode($component->effects['download']['content'])));

    return (string) $zip->getFromName('xl/worksheets/sheet1.xml');
}

beforeEach(fn () => $this->actingAs(user()));

it('exports the same totals as the page, as numbers (AC-56)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    seat($s, [$r]);
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);

    livewire(CustomerBalancesPage::class)->assertSee('13,750');
    $rows = exportedRows(livewire(CustomerBalancesPage::class)->callAction('export'));

    expect($rows)->toHaveCount(3)->and($rows[0])->toContain('المتبقي')
        ->and($rows[2][array_search('المتبقي', $rows[0], true)])->toEqual(13750)
        ->and($rows[1][array_search('المتبقي', $rows[0], true)])->toEqual(13750);
});

it('exports only what the filters leave', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];

    $rows = exportedRows(livewire(CustomerBalancesPage::class)->fillForm(['customer_id' => $b->customer_id])->callAction('export'));

    expect(json_encode($rows))->toContain($b->reference)->not->toContain($a->reference);
});

it('writes a name that looks like a formula as text (Review Focus 5)', function (string $name) {
    $s = season();
    reservation($s, customer(name: $name));

    // The file itself: the reader turns every text that starts with "=" into a formula.
    expect(sheetXml(livewire(CustomerBalancesPage::class)->callAction('export')))
        ->toMatch('/t="inlineStr"[^>]*><is><t[^>]*>'.preg_quote(e($name), '/').'<\/t>/')
        ->not->toContain('<f>');
})->with(['=1+1', '+1', '-1', '@SUM(A1)', '=HYPERLINK("http://example.test")']);

it('writes piasters exactly, and an amount that is not final as text', function () {
    $s = season();
    spend($s, OutflowCategory::Other, '19.50');
    spend($s, OutflowCategory::Other, '0.05');
    $r = reservation($s, customer());

    $flow = array_values(exportedSheets(livewire(CashFlowPage::class)->callAction('export')))[0];
    $cells = collect($flow)->map(fn ($row) => $row->cells[1] ?? null)->filter(fn ($cell) => $cell instanceof NumericCell);
    expect($cells->map->getValue()->all())->toContain(19.55);

    $rows = exportedRows(livewire(CustomerBalancesPage::class)->callAction('export'));
    expect($rows[1][array_search('الإجمالي', $rows[0], true)])->toBe('غير محدد')
        ->and($rows[1][0])->toBe($r->reference);
});

it('uses the language and direction of the user', function () {
    reservation(season(), customer());
    $xml = fn (): string => sheetXml(livewire(CustomerBalancesPage::class)->callAction('export'));

    expect($xml())->toContain('المتبقي')->toContain('rightToLeft="true"');
    app()->setLocale('en');
    expect($xml())->toContain('Remaining')->not->toContain('rightToLeft="true"')->not->toMatch('/<t[^>]*>المتبقي/u');
});

it('exports every filtered row of a list, not only the visible page', function () {
    $s = season();
    $other = reservation(season(2028), customer('01212345678', 'موسم آخر'));
    $customers = array_map(fn (int $i) => customer('010123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), "عميل {$i}"), range(1, 30));
    foreach ($customers as $c) {
        reservation($s, $c);
    }

    $rows = exportedRows(livewire(ListReservations::class)->callAction('export'));
    expect($rows)->toHaveCount(31)->and(json_encode($rows))->not->toContain($other->reference);

    expect(exportedRows(livewire(ListReservations::class)->searchTable($customers[4]->name)->callAction('export')))->not->toHaveCount(31)
        ->and(exportedRows(livewire(ListCustomers::class)->callAction('export')))->toHaveCount(32)
        ->and(exportedRows(livewire(ListCustomers::class)->callAction('export'))[1])->toContain('01012345630');   // text, so the first 0 stays
});

it('offers no CSV or PDF anywhere', function () {
    $offenders = collect(File::allFiles(app_path()))->filter(fn ($f) => preg_match('/\bcsv\b|ExportAction|dompdf|\.pdf\'/i', $f->getContents()) === 1)->map->getRelativePathname()->values()->all();

    expect($offenders)->toBe([]);
});
