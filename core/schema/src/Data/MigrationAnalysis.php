<?php

declare(strict_types=1);

namespace Flex\Schema\Data;

/** Static evidence for one migration before host-specific names are resolved. */
final readonly class MigrationAnalysis
{
    /**
     * @param  list<MigrationTable>  $createdTables
     * @param  list<MigrationTable>  $alteredTables
     * @param  list<string>  $droppedTables
     * @param  list<MigrationIndex>  $createdIndexes
     * @param  list<string>  $unrecognizedEffects
     * @param  list<MigrationIssue>  $issues
     */
    public function __construct(
        public bool $withinTransaction = true,
        public bool $hasTablesFalse = false,
        public ?string $extendsClass = null,
        public ?string $declaredConnection = null,
        public array $createdTables = [],
        public array $alteredTables = [],
        public array $droppedTables = [],
        public array $createdIndexes = [],
        public array $unrecognizedEffects = [],
        public array $issues = [],
    ) {}

    /** @return list<string> */
    public function issueCodes(): array
    {
        return array_map(static fn (MigrationIssue $issue): string => $issue->code->value, $this->issues);
    }
}
