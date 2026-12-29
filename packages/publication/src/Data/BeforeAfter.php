<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use FlexCMS\Content\Documents\Revision;

final readonly class BeforeAfter
{
    public ?int $baseReleaseNo;

    /**
     * @param  array<string, array<string, Revision>>  $beforeRevisions  documentId => locale => Revision
     * @param  array<string, array<string, Revision>>  $afterRevisions  documentId => locale => Revision
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     * @param  array<string, string>  $sourceVersions
     */
    public function __construct(
        public ?int $baseGeneration,
        public array $beforeRevisions,
        public array $afterRevisions,
        public array $lockedValuesByInstance = [],
        public array $themeDefaultsByBlock = [],
        public array $sourceVersions = [],
        public bool $verifyIndex = true,
    ) {
        $this->baseReleaseNo = $baseGeneration;
    }
}
