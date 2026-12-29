<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Packman\Attributes\Internal;

#[Internal]
final readonly class TestDatabaseIdentity
{
    public function __construct(
        public string $driver,
        public string $host,
        public int $port,
        public string $database,
        public string $currentDatabase,
        public string $serverVersion,
        public int $probeBackendPid,
    ) {}

    /**
     * @return array<string, int|string>
     */
    public function toReceipt(): array
    {
        return [
            'driver' => $this->driver,
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'current_database' => $this->currentDatabase,
            'server_version' => $this->serverVersion,
            'probe_backend_pid' => $this->probeBackendPid,
        ];
    }
}
