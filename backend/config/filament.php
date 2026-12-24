<?php

declare(strict_types=1);

// Only the settings that differ from Filament's defaults.
return [

    // Filament reads its notifications from this store after every update. On Redis, an outage would
    // show an error page for a change that was already saved, and people would enter it again.
    'cache_store' => 'database',

];
