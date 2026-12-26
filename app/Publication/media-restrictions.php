<?php

declare(strict_types=1);

$readEnv = static function (string $key): ?string {
    $value = $_ENV[$key] ?? getenv($key);

    return is_string($value) ? $value : null;
};

// Operator configuration. Provision/authenticate C10 separately; runtime never seeds it.
return [
    'installation_id' => $readEnv('MEDIA_RESTRICTIONS_INSTALLATION_ID'),
    'directory' => $readEnv('MEDIA_RESTRICTIONS_DIRECTORY'),
    'secret' => $readEnv('MEDIA_RESTRICTIONS_SECRET'),
];
