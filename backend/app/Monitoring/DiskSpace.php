<?php

declare(strict_types=1);

namespace App\Monitoring;

use Illuminate\Support\Facades\Storage;

/** The space where the receipts are. The database is on the same disk. */
class DiskSpace
{
    private const int MIN_FREE_BYTES = 5 * 1024 ** 3;

    private const int MIN_FREE_PERCENT = 10;

    public function isLow(): bool
    {
        return $this->free() < self::MIN_FREE_BYTES || $this->free() * 100 < $this->total() * self::MIN_FREE_PERCENT;
    }

    public function free(): int
    {
        return (int) disk_free_space($this->path());
    }

    public function total(): int
    {
        return (int) disk_total_space($this->path());
    }

    private function path(): string
    {
        $path = Storage::disk('receipts')->path('');

        return is_dir($path) ? $path : storage_path(); // no receipt was saved yet
    }
}
