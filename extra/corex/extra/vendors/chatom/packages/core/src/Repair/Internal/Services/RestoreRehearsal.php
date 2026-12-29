<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Schema\Internal\Services\SchemaInspector;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * REC-RESTORE inventory on a disposable connection.
 */
#[Internal]
final readonly class RestoreRehearsal
{
    public function __construct(private SpaceTransactions $transactions) {}

    /**
     * @return array{connection: string, tables: list<string>}
     */
    public function inventory(Connection $connection): array
    {
        $tables = (new SchemaInspector)->tables($connection);

        return [
            'connection' => (string) $connection->getName(),
            'tables' => $tables,
        ];
    }

    public function assertDisposable(Space $space, Connection $connection): void
    {
        $spaceConnection = $this->transactions->connection($space->spaceId())->getName();
        $name = (string) $connection->getName();

        if ($name === '' || $name === $spaceConnection) {
            throw new InvalidArgumentException('restore_not_disposable');
        }
    }
}
