<?php

declare(strict_types=1);

namespace Flex\Runtime\Database;

use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Runtime\Data\CellDatabaseOptions;
use Flex\Runtime\Data\PostgresEndpoint;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;

/** Projects typed host routes to the Laravel connection format at the bootstrap boundary. */
final readonly class DatabaseConfigFactory
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function make(string $cell, SchemaSearchPath $searchPath, CellDatabaseOptions $options): array
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $cell) !== 1) {
            throw new InvalidArgumentException('Invalid cell identifier.');
        }

        $connection = static fn (string $name, PostgresEndpoint $endpoint): array => [
            'driver' => 'pgsql',
            'host' => $endpoint->host,
            'port' => $endpoint->port,
            'database' => $endpoint->database,
            'username' => $endpoint->username,
            'password' => $endpoint->password,
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => implode(',', $searchPath->schemas),
            'sslmode' => $options->sslMode->value,
            'sslrootcert' => $options->sslRootCertificate,
            'connect_timeout' => $options->connectTimeoutSeconds,
            'application_name' => $cell.'-'.$name,
            'options' => self::pdoOptions(),
        ];

        $connections = [
            'control' => $connection('control', $options->control),
            'tenant' => $connection('tenant', $options->tenant),
        ];
        if ($options->central !== null) {
            $connections['central'] = $connection('central', $options->central);
            $connections['central']['search_path'] = 'integration,ext,pg_temp';
        }
        if ($options->direct !== null) {
            $connections['pgsql_direct'] = $connection('direct', $options->direct);
        }

        return $connections;
    }

    /**
     * No persistent handle or server-side prepared statement may outlive a pooled transaction.
     *
     * @param  array<int|string, mixed>  $options
     * @return array<int|string, mixed>
     */
    public static function pdoOptions(array $options = []): array
    {
        if (($options[PDO::ATTR_PERSISTENT] ?? false) !== false) {
            throw new InvalidArgumentException('Persistent PostgreSQL PDO connections are forbidden.');
        }

        return [
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
            Pgsql::ATTR_DISABLE_PREPARES => true,
        ] + $options;
    }
}
