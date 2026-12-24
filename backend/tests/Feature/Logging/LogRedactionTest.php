<?php

declare(strict_types=1);

use App\Support\Logging\RedactingTap;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

it('writes no phone number or secret to the log file', function (string $channel) {
    $path = storage_path('logs/redaction-test.log');
    config(['logging.channels.single.path' => $path, 'logging.channels.stack.channels' => ['single']]);

    try {
        Log::channel($channel)->error('Failed for {phone} with {token}', [
            'phone' => '+20 111 234 5678', 'token' => 'abc-secret', 'exception' => new RuntimeException('key 01112345678 exists'),
        ]);
        $log = File::get($path);
    } finally {
        File::delete($path);
    }

    expect($log)->toContain('Failed for [number…678] with [redacted]', 'RuntimeException')
        ->not->toContain('111 234', '0111234', 'abc-secret');
})->with(['single', 'stack']);

it('redacts every channel that writes somewhere', function () {
    $open = collect(config('logging.channels'))->except(['null', 'emergency'])
        ->reject(fn (array $c) => in_array(RedactingTap::class, $c['tap'] ?? [], true))->keys()->all();
    expect($open)->toBe([]);
});
