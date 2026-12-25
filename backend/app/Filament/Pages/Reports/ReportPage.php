<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Seasons\Season;
use App\Filament\Reports\ExcelExport;
use App\Filament\Reports\ReportTable;
use App\Filament\Support\NavigationGroup;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A page of filters and tables. Its Excel file holds the same tables. */
abstract class ReportPage extends Page
{
    /** @var array<string, mixed>|null */
    public ?array $filters = [];

    protected string $view = 'filament.reports.report';

    /** @return list<ReportTable> */
    abstract public function tables(): array;

    /** @return list<Component> */
    abstract protected function filterFields(): array;

    /** The middle of the file name. */
    abstract protected function fileName(): string;

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::Reports;
    }

    public function getTitle(): string
    {
        return (string) static::getNavigationLabel();
    }

    public function mount(): void
    {
        $this->getSchema('form')?->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('filters')->live()->columns(['md' => 2, 'xl' => 4])->components($this->filterFields());
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [ExcelExport::button()->action(fn (): StreamedResponse => ExcelExport::download($this->fileName(), $this->tables()))];
    }

    /** The sum, or "not final" when none of its amounts is known yet. */
    protected static function sum(bool $hasFinal, Money $sum): Money|string
    {
        return $hasFinal ? $sum : __('Not final');
    }

    protected function season(): ?Season
    {
        return Season::query()->find($this->filter('season_id'));
    }

    protected function filter(string $name): mixed
    {
        return filled($this->filters[$name] ?? null) ? $this->filters[$name] : null;
    }
}
