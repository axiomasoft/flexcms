<?php

declare(strict_types=1);

namespace Flex\Runtime\Data;

use InvalidArgumentException;
use SensitiveParameter;

/** One explicit route, with the credentials of its own runtime or migration role. */
final readonly class PostgresEndpoint
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        #[SensitiveParameter] public string $password,
    ) {
        foreach ([$host, $database, $username] as $value) {
            if (trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('PostgreSQL requires an explicit host, database and login.');
            }
        }
        if ($port < 1 || $port > 65_535) {
            throw new InvalidArgumentException('PostgreSQL port must be between 1 and 65535.');
        }
    }

    /** @return array{host: string, port: int, database: string, username: string} */
    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'database' => $this->database, 'username' => $this->username];
    }
}
