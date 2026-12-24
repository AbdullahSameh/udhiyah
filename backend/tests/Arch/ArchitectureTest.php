<?php

declare(strict_types=1);
use Illuminate\Support\Facades\File;

arch('domain is independent of adapters')->expect('App\Domain')->not->toUse(['App\Filament', 'App\Http', 'App\Telegram', 'App\Ai']);
arch('support is independent of domain')->expect('App\Support')->not->toUse('App\Domain');
arch('strict types everywhere')->expect('App')->toUseStrictTypes();
arch('money, shares and weight never touch floats')->expect('App\Support')->not->toUse(['round', 'floor', 'ceil', 'fdiv', 'floatval', 'number_format']);
it('has no float in domain or support code', function () {
    $files = collect(File::allFiles([app_path('Domain'), app_path('Support')]))
        ->filter(fn ($f) => preg_match('/\bfloat\b|\(double\)/i', $f->getContents()) === 1)->map->getRelativePathname()->values()->all();
    expect($files)->toBe([]);
});
