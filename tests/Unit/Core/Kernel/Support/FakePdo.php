<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel\Support;

use PDO;

/**
 * Lightweight in-memory PDO stand-in using SQLite :memory: to support real \PDO type checks,
 * spl_object_id drift detection, and inTransaction() state tracking in unit tests.
 */
final class FakePdo extends PDO
{
    public bool $simulatedInTransaction = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function inTransaction(): bool
    {
        return $this->simulatedInTransaction;
    }
}
