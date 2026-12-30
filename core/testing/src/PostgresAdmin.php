<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use FlexCMS\Runtime\PostgresIdentity;
use PDO;
use Pdo\Pgsql;
use RuntimeException;

final class PostgresAdmin
{
    private ?PDO $pdo = null;

    public function __construct(
        private readonly string $host,
        private readonly string $port,
        private readonly string $database,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $password,
    ) {}

    public function catalog(): PostgresCatalog
    {
        return new PostgresCatalog($this->host, $this->pdo(...));
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if (! TestGuardConfig::validHost($this->host)
            || preg_match('/\A[0-9]{1,5}\z/', $this->port) !== 1 || (int) $this->port < 1 || (int) $this->port > 65535
            || preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $this->database) !== 1 || $this->username === '') {
            throw new UnsafeDatabaseTargetException('Invalid or missing explicit PostgreSQL admin connection settings.');
        }
        $pdo = new PDO('pgsql:host='.$this->host.';port='.$this->port.';dbname='.$this->database.';connect_timeout=5',
            $this->username, $this->password, [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        PostgresIdentity::verify($pdo, $this->database, $this->username);
        if ($pdo->exec("SET statement_timeout = '15s'; SET lock_timeout = '5s'") === false) {
            throw new RuntimeException('Cannot set bounded PostgreSQL admin timeouts.');
        }

        return $this->pdo = $pdo;
    }
}
