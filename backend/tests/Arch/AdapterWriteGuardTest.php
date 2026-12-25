<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('keeps Filament from writing models directly', function () {
    $offenders = collect(File::allFiles(app_path('Filament')))
        ->filter(fn ($f) => preg_match('/(->save\(|->update\(|->delete\(|::create\(|->forceFill\(|DB::|DeleteAction|DeleteBulkAction)/', $f->getContents()))
        ->map->getRelativePathname()->values()->all();
    expect($offenders)->toBe([]);
});
