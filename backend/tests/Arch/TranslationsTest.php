<?php

declare(strict_types=1);

use App\Support\Exceptions\UserFacingException;
use Illuminate\Support\Facades\File;

it('has a message for every user-facing error code in both languages (D-31)', function (string $locale) {
    $missing = collect(File::allFiles(app_path()))
        ->map(fn ($f) => 'App\\'.str_replace(['/', '.php'], ['\\', ''], $f->getRelativePathname()))
        ->filter(fn ($c) => class_exists($c) && is_subclass_of($c, UserFacingException::class) && ! (new ReflectionClass($c))->isAbstract())
        ->map(fn ($c) => (new ReflectionClass($c))->newInstanceWithoutConstructor()->errorCode())
        ->reject(fn ($code) => trans()->hasForLocale("domain.$code", $locale))->values()->all();  // hasForLocale: no silent fallback to English
    expect($missing)->toBe([]);
})->with(['ar', 'en']);
