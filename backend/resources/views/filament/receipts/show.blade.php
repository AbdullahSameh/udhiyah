<div>
    @if ($isImage)
        <img src="{{ $url }}" alt="{{ __('Receipt') }}" style="max-width: 100%; margin-inline: auto">
    @endif

    <x-filament::link :href="$url" target="_blank" style="margin-top: 1rem">
        {{ __('Open in a new tab') }}
    </x-filament::link>
</div>
