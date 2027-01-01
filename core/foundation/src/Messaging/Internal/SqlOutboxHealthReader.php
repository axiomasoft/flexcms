<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Internal;

use Flex\Foundation\Messaging\Contracts\OutboxHealthReader;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
final readonly class SqlOutboxHealthReader implements OutboxHealthReader
{
    public function __construct(
        private ?ConnectionResolverInterface $connections = null,
        private string $table = ClassicOutboxSchema::EVENTS_TABLE,
    ) {}

    public function failedEventCount(): int
    {
        if (! $this->connections instanceof ConnectionResolverInterface) {
            return 0;
        }

        try {
            $conn = $this->connections->connection();
            if ($conn instanceof Connection && $conn->getDriverName() === 'pgsql') {
                $exists = $conn->scalar('SELECT to_regclass(?)', [$this->table]);
                if ($exists === null) {
                    return 0;
                }
            }

            return $conn->table($this->table)->where('status', 'failed')->count();
        } catch (Throwable) {
            return 0;
        }
    }
}
