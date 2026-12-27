<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

const WRITES = '/(->save\(|->update\(|->delete\(|::create\(|->insert\w*\(|->upsert\(|::upsert\(|->forceFill\(|DB::|DeleteAction|DeleteBulkAction)/';

function filesThatWrite(string $directory): array
{
    return is_dir(app_path($directory)) ? collect(File::allFiles(app_path($directory)))
        ->filter(fn (SplFileInfo $f) => preg_match(WRITES, $f->getContents()) === 1)
        ->map(fn (SplFileInfo $f) => str_replace('\\', '/', $f->getRelativePathname()))->sort()->values()->all() : [];
}

it('keeps the panel and the shared texts from writing models directly', function () {
    expect(filesThatWrite('Filament'))->toBe([])->and(filesThatWrite('Presentation'))->toBe([]);
});

it('lets the bot write only its own tables', function () {
    foreach (filesThatWrite('Telegram') as $file) {
        expect($file)->toMatch('#^(Transport|Jobs|Conversation|Group)/#');
        // What it knows about business records it only reads.
        $code = File::get(app_path("Telegram/{$file}"));
        preg_match_all('/(?:DB::table\(\'(\w+)\'|(\w+)::(?:query\(\)->)?(?:create|insert|upsert|update))/', $code, $m);
        expect(array_diff(array_filter([...$m[1], ...$m[2]]), ['TelegramUpdate', 'OutboxMessage', 'TelegramSession', 'AnnouncedOperation', 'GroupCard', 'HeldPhoto', 'DraftReminder']))->toBe([]);
    }
});
