<?php

declare(strict_types=1);

return [
    'lease_seconds' => 60,
    'max_attempts' => 5,
    // Set to null when an external cron invokes flex:scheduler:sweep directly.
    'sweep_cron' => '* * * * *',
    // kind => ['handler' => DueWakeupHandler::class, 'version' => 'stable/1']
    'handlers' => [],
];
