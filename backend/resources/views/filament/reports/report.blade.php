@php
    use App\Filament\Reports\ReportTable;
@endphp

<x-filament-panels::page>
    {{ $this->form }}

    @forelse ($this->tables() as $table)
        <div class="fi-ta">
            <div class="fi-ta-ctn">
                <div class="fi-ta-main">
                    <div class="fi-ta-header">
                        <h2 class="fi-ta-header-heading">{{ $table->title }}</h2>
                        @if ($table->note !== null)
                            <p class="fi-ta-header-description">{{ $table->note }}</p>
                        @endif
                    </div>

                    <div class="fi-ta-content-ctn">
                        <table class="fi-ta-table" style="white-space: nowrap">
                            <thead>
                                <tr>
                                    @foreach ($table->columns as $column)
                                        <th scope="col" @class(['fi-ta-header-cell', 'fi-align-end' => $column->isAmount])>{{ $column->label }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($table->rows as $index => $row)
                                    <tr class="fi-ta-row">
                                        @foreach ($table->columns as $column)
                                            <td @class(['fi-ta-cell', 'fi-align-end' => $column->isAmount])>
                                                <div @class(['fi-ta-text', 'fi-align-end' => $column->isAmount])>
                                                    @if ($loop->first && filled($table->urls[$index] ?? null))
                                                        <x-filament::link :href="$table->urls[$index]">{{ ReportTable::text($row[$column->key] ?? null) }}</x-filament::link>
                                                    @else
                                                        <span class="fi-ta-text-item fi-size-sm">{{ ReportTable::text($row[$column->key] ?? null) }}</span>
                                                    @endif
                                                </div>
                                            </td>
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr class="fi-ta-row">
                                        <td class="fi-ta-cell" colspan="{{ count($table->columns) }}">
                                            <div class="fi-ta-text"><span class="fi-ta-placeholder">{{ __('Nothing here yet') }}</span></div>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                            @if ($table->totals !== null && $table->rows !== [])
                                <tfoot>
                                    <tr class="fi-ta-row fi-ta-summary-row">
                                        @foreach ($table->columns as $column)
                                            <td @class(['fi-ta-cell', 'fi-align-end' => $column->isAmount])>
                                                <div @class(['fi-ta-text', 'fi-align-end' => $column->isAmount])>
                                                    <strong class="fi-ta-text-item fi-size-sm fi-font-bold">{{ isset($table->totals[$column->key]) ? ReportTable::text($table->totals[$column->key]) : '' }}</strong>
                                                </div>
                                            </td>
                                        @endforeach
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>
                </div>
            </div>
        </div>
    @empty
        <x-filament::section>{{ __('Nothing here yet') }}</x-filament::section>
    @endforelse
</x-filament-panels::page>
