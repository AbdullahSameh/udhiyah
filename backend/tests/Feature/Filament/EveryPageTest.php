<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftType;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\ReceiptService;
use App\Domain\Groups\GroupAllocationService;
use App\Filament\Pages\Reports\ReportPage;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\Entry;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

/** One of everything, with every kind of value filled in. */
function fullSeason(): void
{
    Storage::fake('receipts');
    $s = season(priceEgp: '200', feeEgp: '5000');
    $o = farmOrder($s, priceEgp: '197');
    $c = cow($o, '450', 'A-1');
    $g = group($s);
    addMembers($g, [reservation($s, customer(secondPhone: '01012345678'), '1/4', 'مستفيد')]);
    assignCow($g, $c);
    app(GroupAllocationService::class)->assignCow(actor(), $g, cow($o), replace: true, reason: 'تبديل');
    app(FarmService::class)->addInstallment(actor(), $o);
    $r = reservation($s, customer('01212345678'));
    $tx = pay($r->customer, $s, '500', [[$r, '400']]);
    app(ReceiptService::class)->attach(actor(), $tx, temporaryFile(jpeg()));
    payFarm($o->farm, $s, '300', [[$o, '200']]);
    draft(DraftType::CustomerPayment, ['payer' => $r->customer_id, 'amount' => '700', 'method' => 'cash']);
}

/** @return Collection<string, class-string> every page class of every resource, by its name in the route */
function resourcePages(string $kind): Collection
{
    return collect(Filament::getPanel('admin')->getResources())->mapWithKeys(fn (string $r) => [$r => $r::getPages()[$kind]->getPage()]);
}

it('opens every list, create and view page in both languages', function (string $locale) {
    fullSeason();
    $this->actingAs(user()->forceFill(['locale' => $locale]));
    $resources = Filament::getPanel('admin')->getResources();
    expect($resources)->toHaveCount(10);

    foreach ($resources as $resource) {
        $record = $resource::getModel()::query()->first();
        $this->get($resource::getUrl('index'))->assertOk()->assertSee($resource::getPluralModelLabel());
        ! $resource::hasPage('create') || $this->get($resource::getUrl('create'))->assertOk();
        $this->get($resource::getUrl('view', ['record' => $record]))->assertOk();
    }
})->with(['ar', 'en']);

it('opens every report page empty and with data in both languages', function (string $locale) {
    $this->actingAs(user()->forceFill(['locale' => $locale]));
    $pages = collect(Filament::getPanel('admin')->getPages())->filter(fn (string $page) => is_subclass_of($page, ReportPage::class));
    expect($pages)->toHaveCount(5);

    foreach ([false, true] as $withData) {
        if ($withData) {
            fullSeason();
        }
        foreach ($pages as $page) {
            $this->get($page::getUrl())->assertOk()->assertSee($page::getNavigationLabel());
        }
    }
})->with(['ar', 'en']);

it('labels every report, line and heading in Arabic (D-31)', function () {
    fullSeason();
    $this->actingAs(user());

    foreach (collect(Filament::getPanel('admin')->getPages())->filter(fn (string $page) => is_subclass_of($page, ReportPage::class)) as $page) {
        $component = livewire($page)->instance();
        $labels = collect([$page::getNavigationLabel(), $page::getNavigationGroup()->getLabel(), ...array_map(fn ($f) => $f->getLabel(), $component->getSchema('form')->getFlatFields(withHidden: true))]);
        foreach ($component->tables() as $table) {
            $labels->push($table->title, ...array_map(fn ($c) => $c->label, $table->columns), ...array_column($table->rows, 'line'));
        }
        expect($labels->reject(fn ($l) => preg_match('/\p{Arabic}/u', (string) $l) === 1)->values()->all())->toBe([]);
    }
});

it('labels every column, field, entry and action in Arabic (D-31)', function () {
    fullSeason();
    $this->actingAs(user());
    $labels = collect();
    $collect = function (string $where, iterable $items) use ($labels): void {
        foreach ($items as $item) {
            $labels->push("{$where}: ".strip_tags((string) ($item->getLabel() instanceof Closure ? '' : $item->getLabel())));
        }
    };

    foreach (Filament::getPanel('admin')->getResources() as $resource) {
        $record = $resource::getModel()::query()->first();
        $name = class_basename($resource);
        $labels->push("{$name}: ".$resource::getModelLabel(), "{$name}: ".$resource::getPluralModelLabel());

        $table = livewire($resource::getPages()['index']->getPage())->instance()->getTable();
        $collect("{$name} table", [...$table->getColumns(), ...$table->getFlatActions(), ...$table->getFilters()]);

        if ($resource::hasPage('create')) {
            $collect("{$name} form", livewire($resource::getPages()['create']->getPage())->instance()->getSchema('form')->getFlatFields(withHidden: true));
        }

        /** @var ViewRecord<Model> $view */
        $view = livewire($resource::getPages()['view']->getPage(), ['record' => $record->getKey()])->instance();
        $collect("{$name} view", array_filter($view->getSchema('infolist')->getFlatComponents(withHidden: true), fn ($c) => $c instanceof Entry || $c instanceof Field));

        foreach ($resource::getRelations() as $manager) {
            $labels->push(class_basename($manager).': '.$manager::getTitle($record, $view::class));
            $table = livewire($manager, ['ownerRecord' => $record, 'pageClass' => $view::class])->instance()->getTable();
            $labels->push(class_basename($manager).' when empty: '.$table->getEmptyStateHeading());
            expect($table->getEmptyStateHeading())->not->toMatch('/[A-Za-z]/');
            $collect(class_basename($manager), [...$table->getColumns(), ...$table->getFlatActions(), ...$table->getFilters()]);
        }
    }

    expect($labels->count())->toBeGreaterThan(80)
        ->and($labels->reject(fn (string $l) => preg_match('/: .*\p{Arabic}/u', $l) === 1)->unique()->values()->all())->toBe([]);
});

it('has Arabic for the texts Filament has not translated', function (string $key) {
    app()->setLocale('ar');
    expect(__($key))->toMatch('/\p{Arabic}/u');
})->with(['filament-forms::components.select.required_description', 'filament-forms::components.select.error_message', 'filament::components/required-mark.label']);
