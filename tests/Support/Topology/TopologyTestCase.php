<?php

declare(strict_types=1);

namespace Tests\Support\Topology;

use Illuminate\Support\Facades\DB;
use Tests\Support\AssembledAppTestCase;
use Throwable;

/** Physical databases are created on demand, even during bootstrap, and belong to this test only. */
abstract class TopologyTestCase extends AssembledAppTestCase
{
    /** @var array<string, AccountDatabase> */
    private array $databases = [];

    protected function accountDatabase(string $cluster): AccountDatabase
    {
        return $this->databases[$cluster] ??= new AccountDatabase($cluster);
    }

    protected function setUp(): void
    {
        try {
            parent::setUp();
        } catch (Throwable $failure) {
            $this->dropDatabases();
            throw $failure;
        }
    }

    protected function tearDown(): void
    {
        try {
            DB::setDefaultConnection('pgsql');
            parent::tearDown();
        } finally {
            $this->dropDatabases();
        }
    }

    private function dropDatabases(): void
    {
        foreach ($this->databases as $database) {
            $database->drop();
        }
        $this->databases = [];
    }
}
