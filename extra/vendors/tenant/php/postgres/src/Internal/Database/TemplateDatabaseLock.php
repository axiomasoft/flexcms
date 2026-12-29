<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;

/**
 * Locks a golden template database against non-management runtime access while keeping ALLOW_CONNECTIONS = true.
 *
 * @internal
 */
#[Internal]
final class TemplateDatabaseLock
{
    public static function lock(Connection $connection, string $templateDatabase, string $managementRole): void
    {
        if (! PostgresIdentifier::isValid($templateDatabase) || ! PostgresIdentifier::isValid($managementRole)) {
            throw new TemplateIntegrityException('Invalid PostgreSQL identifier.');
        }

        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new TemplateIntegrityException('Template locking must run outside a transaction.');
        }

        $config = PostgresRoute::enforceNonPersistent(DbRow::configMap($connection));
        if (! PostgresRoute::isDirect($config)) {
            throw new TemplateIntegrityException('Template locking requires a direct PostgreSQL route.');
        }

        $database = $connection->selectOne('SELECT oid FROM pg_database WHERE datname = ?', [$templateDatabase]);
        if (! is_object($database)) {
            throw new TemplateIntegrityException('The requested template database does not exist.');
        }

        $quotedDb = PostgresIdentifier::quote($templateDatabase);
        $quotedRole = PostgresIdentifier::quote($managementRole);

        // Keep ALLOW_CONNECTIONS = true so TemplateIntegrityVerifier can connect directly as managementRole.
        $pdo->exec('ALTER DATABASE '.$quotedDb.' WITH IS_TEMPLATE = true ALLOW_CONNECTIONS = true');
        $pdo->exec('REVOKE CONNECT, TEMPORARY ON DATABASE '.$quotedDb.' FROM PUBLIC');
        $pdo->exec('GRANT CONNECT ON DATABASE '.$quotedDb.' TO '.$quotedRole);
    }
}
