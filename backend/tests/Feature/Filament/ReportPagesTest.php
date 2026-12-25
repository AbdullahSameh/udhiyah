<?php

declare(strict_types=1);

use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Seasons\SeasonService;
use App\Filament\Pages\Reports\CashFlowPage;
use App\Filament\Pages\Reports\CustomerBalancesPage;
use App\Filament\Pages\Reports\FarmAccountsPage;
use App\Filament\Pages\Reports\OverviewPage;
use App\Filament\Pages\Reports\SeasonResultPage;
use App\Filament\Resources\Reservations\ReservationResource;

use function Pest\Livewire\livewire;

beforeEach(fn () => $this->actingAs(user()));

it('shows what every customer owes, and who is not final yet', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    [$r, $loose] = [reservation($s, customer()), reservation($s, customer('01012345678', 'محمود علي'))];
    seat($s, [$r]);
    pay($r->customer, $s, '10,500', [[$r, '10,000']]);

    livewire(CustomerBalancesPage::class)
        ->assertSee([$r->reference, $loose->reference, '23,750', '13,750 ج.م', 'غير محدد', '500 ج.م', 'حجوزات مبلغها غير محدد وليست في الإجمالي: 1'])
        ->assertSeeHtml(ReservationResource::getUrl('view', ['record' => $r]))
        ->fillForm(['only_owing' => true])->assertSee($r->reference)->assertDontSee($loose->reference)
        ->fillForm(['only_owing' => false, 'customer_id' => $loose->customer_id])->assertSee($loose->reference)->assertDontSee($r->reference);
});

it('shows each farm line apart', function () {
    $s = season();
    $o = farmOrder($s, 1, '195');
    cow($o, '450');
    payFarm($o->farm, $s, '89,000', [[$o, '88,650']]);

    livewire(FarmAccountsPage::class)->assertSee(['مزرعة الخير', $o->reference, '87,750 ج.م', '88,650 ج.م', '900 ج.م', '350 ج.م']);
});

it('shows the lines of the season result without adding them up to a profit', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    seat($s, [reservation($s, customer(), '1/1')], $c = cow(farmOrder($s, 1, '197'), '450'));
    spend($s, OutflowCategory::Slaughtering, '4,000');

    livewire(SeasonResultPage::class)->assertSee(['1,350 ج.م', '5,000 ج.م', '4,000 ج.م', '1,000 ج.م', $c->reference]);
});

it('shows groups and cows in the overview', function () {
    $s = season();
    farmOrder($s, 7);
    seat($s, [reservation($s, customer(), '1/1')]);
    reservation($s, customer('01012345678'), '1/4');

    livewire(OverviewPage::class)->assertSee(['1 + 1/4', 'مزرعة الخير']);
});

it('labels net cash flow as not profit, and filters it', function () {
    $s = season();
    account(openingEgp: '500');                                                             // so the account's own balance is another number
    pay(customer(), $s, '3,000');
    payFarm(farm(), $s, '1,000');

    livewire(CashFlowPage::class)
        ->assertSee(['صافي التدفق النقدي (ليس ربحًا)', '2,000 ج.م'])
        ->fillForm(['method' => PaymentMethod::InstaPay->value])->assertDontSee('2,000 ج.م')
        ->fillForm(['method' => null, 'to' => '2020-01-01'])->assertDontSee('2,000 ج.م')
        ->fillForm(['to' => null, 'farm_id' => farm()->id])->assertSee("\u{200E}-1,000 ج.م");
});

it('starts with the current season, also a closed one, and can show another', function () {
    $old = season(2026);
    pay(customer(), $old, '111');
    $s = season(2027);
    pay(customer('01012345678'), $s, '222');
    app(SeasonService::class)->close(actor(), app(SeasonService::class)->setCurrent(actor(), $s), 'انتهى');

    livewire(CustomerBalancesPage::class)->assertSee('222 ج.م')->assertDontSee('111 ج.م')
        ->fillForm(['season_id' => $old->id])->assertSee('111 ج.م')->assertDontSee('222 ج.م');
});

it('never shows a line called net profit', function (string $locale) {
    app()->setLocale($locale);
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer(), '1/1');
    seat($s, [$r], cow(farmOrder($s, 1, '197'), '450'));
    pay($r->customer, $s, '100', [[$r, '100']]);

    foreach ([OverviewPage::class, CustomerBalancesPage::class, FarmAccountsPage::class, SeasonResultPage::class, CashFlowPage::class] as $page) {
        $component = livewire($page);
        $file = json_encode(array_map(fn ($rows) => array_map(fn ($row) => $row->toArray(), $rows), exportedSheets($component->callAction('export'))), JSON_UNESCAPED_UNICODE);
        foreach ([$component->html(), $file] as $text) {
            expect($text)->not->toMatch('/net profit|صافي الربح|صافي ربح/iu');
        }
    }
})->with(['ar', 'en']);

it('never adds unknown amounts up to 0', function () {
    $s = season(priceEgp: '200');
    reservation($s, customer());
    payFarm(($o = farmOrder($s, 1))->farm, $s, '700', [[$o, '700']]);
    $table = fn (string $page, int $i = 0) => livewire($page)->instance()->tables()[$i];

    expect($table(CustomerBalancesPage::class)->totals)->toMatchArray(['total' => 'غير محدد', 'remaining' => 'غير محدد', 'overpaid' => 'غير محدد'])
        ->and($table(FarmAccountsPage::class)->rows[0])->toMatchArray(['payable' => 'غير محدد', 'remaining' => 'غير محدد', 'not_final' => 1])
        ->and($table(FarmAccountsPage::class)->totals)->toMatchArray(['payable' => 'غير محدد', 'overpaid' => 'غير محدد'])
        ->and($table(FarmAccountsPage::class)->totals['paid']->piasters)->toBe(70_000)
        ->and($table(SeasonResultPage::class)->note)->toBe('مبالغ غير محددة وليست في هذه البنود: حجوزات 1، اتفاقات مزارع 1');
});
