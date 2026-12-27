<?php

declare(strict_types=1);

use App\Filament\Pages\SystemStatusPage;
use App\Monitoring\AlertKind;
use App\Monitoring\Alerts;

use function Pest\Livewire\livewire;

beforeEach(function () {
    fakeWorkers(false);
    config(['app.release' => 'abc1234']);
});

it('shows each check, the open problems and the ones that are over', function (string $locale, string $down, string $over) {
    $this->actingAs(user()->forceFill(['locale' => $locale]));
    $alerts = app(Alerts::class);
    $alerts->report(AlertKind::Disk, true);
    $alerts->report(AlertKind::Finance, true, 2);
    $alerts->report(AlertKind::Finance, false);

    $this->get(SystemStatusPage::getUrl())->assertOk()->assertSee(SystemStatusPage::getNavigationLabel())
        ->assertSee($down)->assertSee($over)->assertSee('abc1234');
})->with([['ar', 'متوقف', 'انتهت'], ['en', 'Down', 'Over']]);

it('only reads', function () {
    $this->actingAs(user());
    expect(livewire(SystemStatusPage::class)->instance()->getCachedHeaderActions())->toBe([]);
});
