<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;

it('has an Arabic translation for every label of the panel and the bot, and no Arabic text in code', function () {
    $files = collect(File::allFiles(array_filter([app_path('Filament'), app_path('Presentation'), app_path('Telegram'), app_path('Monitoring')], is_dir(...))))->map->getContents();
    $labels = $files->flatMap(fn ($c) => preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)+)'/", $c, $m) ? $m[1] : []);
    expect($labels)->not->toBeEmpty()
        ->and($labels->diff(array_keys(json_decode(File::get(lang_path('ar.json')), true)))->values()->all())->toBe([])
        ->and($files->filter(fn ($c) => preg_match('/\p{Arabic}/u', $c))->count())->toBe(0);
});
it('has every Laravel validation message in Arabic', function () {
    $keys = fn (string $file) => array_keys(Arr::dot(Arr::except(require $file, ['custom', 'attributes'])));
    expect($keys(lang_path('ar/validation.php')))->toBe($keys(base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php')))
        ->and(collect(Arr::dot(require lang_path('ar/validation.php')))->filter(fn ($m) => is_string($m) && preg_match('/\p{Arabic}/u', $m) !== 1)->all())->toBe([]);
});
