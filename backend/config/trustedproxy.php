<?php

declare(strict_types=1);

return [
    // Whose X-Forwarded-* headers are believed. Empty in development: nobody's.
    'proxies' => env('TRUSTED_PROXIES'),
];
