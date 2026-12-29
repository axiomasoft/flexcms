<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Database\Migrations\Migrator;
use Packman\Attributes\Internal;

/** The Laravel migrations journal and the migration files the migrator sees — the only execution truth. */
#[Internal]
final readonly class MigrationJournal
{
    public function __construct(
        private Migrator $migrator,
        private MigrationRepositoryInterface $repository,
        private string $defaultPath,
    ) {}

    /** @return list<string> */
    public function ran(): array
    {
        return $this->repository->repositoryExists() ? array_values($this->repository->getRan()) : [];
    }

    /** @return array<string, string> migration name => path */
    public function files(): array
    {
        return $this->migrator->getMigrationFiles([$this->defaultPath, ...$this->migrator->paths()]);
    }

    public function record(string $migration): void
    {
        if (! $this->repository->repositoryExists()) {
            $this->repository->createRepository();
        }

        $this->repository->log($migration, $this->repository->getNextBatchNumber());
    }

    public function forget(string $migration): void
    {
        $this->repository->delete((object) ['migration' => $migration]);
    }
}
