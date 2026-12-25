<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Finance\FinanceCheck;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\TransactionType;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupFill;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Filament\Pages\Reports\ReportPage;
use Filament\Facades\Filament;

it('creates a demo season that passes the check and opens on every page', function () {
    $this->actingAs(user());
    $this->artisan('app:demo-season')->assertExitCode(0);

    $s = Season::sole();
    $fills = CowGroup::orderBy('id')->get()->map(fn (CowGroup $g) => app(GroupAllocationService::class)->state($g)->fill)->all();
    $farms = reports()->farmAccounts($s);
    expect($s->year)->toBe(2030)->and($s->isOpen())->toBeTrue()
        ->and(app(FinanceCheck::class)->problems())->toBe([])
        ->and([Farm::count(), Customer::count()])->toBe([3, 5])
        ->and($fills)->toHaveCount(3)->toContain(GroupFill::Full)->toContain(GroupFill::Partial)
        ->and($farms->overpaid()->isZero())->toBeFalse()
        ->and(Reservation::where('kept_amount', '>', 0)->count())->toBe(1)
        ->and(FinancialTransaction::distinct()->pluck('type')->sortBy('value')->values()->all())->toEqual(collect(TransactionType::cases())->sortBy('value')->values()->all())
        ->and(reports()->customerBalances($s)->owing())->not->toBe([]);

    foreach (Filament::getPanel('admin')->getResources() as $resource) {
        $this->get($resource::getUrl('index'))->assertOk();
        foreach ($resource::getModel()::query()->get() as $record) {
            $this->get($resource::getUrl('view', ['record' => $record]))->assertOk();
        }
    }
    foreach (Filament::getPanel('admin')->getPages() as $page) {
        ! is_subclass_of($page, ReportPage::class) || $this->get($page::getUrl())->assertOk();
    }
});

it('refuses to create demo data in production or in an existing year', function () {
    user();
    app()->detectEnvironment(fn () => 'production');
    $this->artisan('app:demo-season')->expectsOutputToContain('production')->assertExitCode(1);
    app()->detectEnvironment(fn () => 'testing');

    app(SeasonService::class)->create(actor(), 'موسم', 2030);
    $this->artisan('app:demo-season')->expectsOutputToContain('2030')->assertExitCode(1);
    expect(Season::count())->toBe(1);
});

it('makes a second demo season with the same people and farms', function () {
    user();
    $this->artisan('app:demo-season')->assertExitCode(0);
    $this->artisan('app:demo-season', ['--year' => 2031])->assertExitCode(0);

    expect([Season::count(), Farm::count(), Customer::count()])->toBe([2, 3, 5])->and(app(FinanceCheck::class)->problems())->toBe([]);
});

it('needs a user to act for', function () {
    $this->artisan('app:demo-season')->expectsOutputToContain('app:create-user')->assertExitCode(1);
    expect(Season::count())->toBe(0);
});
