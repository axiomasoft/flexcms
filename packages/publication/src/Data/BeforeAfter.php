<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Content\Documents\Revision;

final readonly class BeforeAfter
{
    public ?int $baseReleaseNo;

    /**
     * @param  array<string, array<string, Revision>>  $beforeRevisions  documentId => locale => Revision
     * @param  array<string, array<string, Revision>>  $afterRevisions  documentId => locale => Revision
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     * @param  array<string, string>  $sourceVersions
     * @param  ?array<string, array<string, mixed>>  $beforeLockedValuesByInstance
     * @param  ?array<string, array<string, mixed>>  $beforeThemeDefaultsByBlock
     */
    public function __construct(
        public ?int $baseGeneration,
        public array $beforeRevisions,
        public array $afterRevisions,
        public array $lockedValuesByInstance = [],
        public array $themeDefaultsByBlock = [],
        public array $sourceVersions = [],
        public bool $verifyIndex = true,
        public ?array $beforeLockedValuesByInstance = null,
        public ?array $beforeThemeDefaultsByBlock = null,
    ) {
        $this->baseReleaseNo = $baseGeneration;
    }
}
