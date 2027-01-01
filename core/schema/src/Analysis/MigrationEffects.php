<?php

declare(strict_types=1);

namespace Flex\Schema\Analysis;

use Flex\Schema\Data\MigrationAnalysis;
use Flex\Schema\Data\MigrationIndex;
use Flex\Schema\Data\MigrationIssue;
use Flex\Schema\Data\MigrationTable;

/** Mutable state shared by the recursive PHP and SQL visitors for one file only. */
final class MigrationEffects
{
    /** @var list<MigrationIssue> */
    public array $issues = [];

    /** @var list<string> */
    public array $unrecognized = [];

    /** @var list<string> */
    public array $droppedTables = [];

    /** @var list<MigrationTable> */
    private array $created = [];

    /** @var array<string, true> */
    private array $createdNames = [];

    /** @var array<string, MigrationTable> */
    private array $altered = [];

    /** @var list<MigrationIndex> */
    private array $indexes = [];

    /** @var array<string, true> */
    private array $droppedIndexes = [];

    public function create(string $name, bool $physical = false): void
    {
        // Preserve duplicates so the planner can reject repeated physical objects.
        $this->created[] = new MigrationTable($name, $physical);
        $this->createdNames[$name] = true;
    }

    public function created(string $name): bool
    {
        return isset($this->createdNames[$name]);
    }

    public function alter(string $name, bool $physical = false): void
    {
        $key = ($physical ? 'physical:' : 'logical:').$name;
        $this->altered[$key] ??= new MigrationTable($name, $physical);
    }

    public function dropIndex(string $name): void
    {
        $this->droppedIndexes[$name] = true;
    }

    public function createIndex(string $name, string $table): void
    {
        $this->indexes[] = new MigrationIndex($name, $table, isset($this->droppedIndexes[$name]));
        unset($this->droppedIndexes[$name]);
    }

    public function report(bool $withinTransaction, bool $hasTablesFalse, ?string $extendsClass, ?string $declaredConnection): MigrationAnalysis
    {
        return new MigrationAnalysis(
            withinTransaction: $withinTransaction,
            hasTablesFalse: $hasTablesFalse,
            extendsClass: $extendsClass,
            declaredConnection: $declaredConnection,
            createdTables: $this->created,
            alteredTables: array_values($this->altered),
            droppedTables: array_values(array_unique($this->droppedTables)),
            createdIndexes: $this->indexes,
            unrecognizedEffects: array_values(array_unique($this->unrecognized)),
            issues: $this->issues,
        );
    }
}
