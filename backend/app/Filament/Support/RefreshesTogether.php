<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Livewire\Attributes\On;

/** A record page and the tables under it are separate components: a change in one must show in the other. */
trait RefreshesTogether
{
    #[On(DomainAction::CHANGED_EVENT)]
    public function showLatestData(): void
    {
        // Receiving the event is enough: the component reads its data again and renders.
    }
}
