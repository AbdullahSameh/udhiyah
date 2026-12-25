<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->svc = app(FarmService::class));
it('gives every order of a farm the one price agreed for the season', function () {
    $s = season(2027);
    $next = season(2028);
    $before = farmOrder($s, farmName: 'مزرعة الخير');                       // ordered before the price is agreed
    farmPrice($s, farm('مزرعة الخير'), '197');
    farmPrice($s, farm('مزرعة البركة'), '198');
    farmPrice($next, farm('مزرعة الخير'), '205');
    $price = fn (FarmOrder $o) => $o->fresh()->agreedPrice()->piasters;
    expect($price($before))->toBe(19700)
        ->and($price(farmOrder($s, farmName: 'مزرعة الخير')))->toBe(19700)
        ->and($price(farmOrder($s, farmName: 'مزرعة البركة')))->toBe(19800)
        ->and($price(farmOrder($next, farmName: 'مزرعة الخير')))->toBe(20500)
        ->and(FarmSeasonPrice::count())->toBe(3);
});
it('sets, corrects and clears a farm season price with history (BD-20, A-3)', function () {
    $s = season();
    $f = farm();
    $set = fn (?string $egp, ?string $reason, int $version) => $this->svc->setSeasonPurchasePrice(actor(), $s, $f, $egp === null ? null : Money::parsePositive($egp), $reason, $version);
    $p = $set('197', null, FarmSeasonPrice::forFarm($s->id, $f->id)->version);
    expect(fn () => $set('198', ' ', $p->version))->toThrow(ReasonRequired::class)
        ->and(fn () => $set('198', 'x', $p->version - 1))->toThrow(StaleVersion::class);
    $p = $set('198', 'خطأ إدخال', $p->version);
    $p = $set(null, 'اتسجل على مزرعة غلط', $p->version);
    expect($p->purchase_price_per_kg)->toBeNull()
        ->and(DB::table('farm_season_price_changes')->orderBy('id')->get(['old_price_per_kg', 'new_price_per_kg'])->map(fn ($r) => array_values((array) $r))->all())
        ->toBe([[null, 19700], [19700, 19800], [19800, null]])
        ->and(AuditLog::where('action', 'farm.season_price_set')->count())->toBe(3);
});
it('keeps purchase prices and statuses off orders and cows (D-17, D-24, D-28)', function () {
    expect(DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public'
        and table_name in ('farm_orders', 'cows') and (column_name ilike '%price%' or column_name = 'status')"))->toBe([]);
});
