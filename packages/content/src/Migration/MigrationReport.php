<?php

declare(strict_types=1);

namespace FlexCMS\Content\Migration;

/**
 * Structured result emitted by SiteBundleImporter (`--dry-run` or live commit).
 */
final readonly class MigrationReport
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(
        public bool $dryRun,
        public int $pagesImported,
        public int $menusImported,
        public int $sectionsImported,
        public int $skipped,
        public array $errors = [],
    ) {}

    /** @return array{dryRun: bool, pagesImported: int, menusImported: int, sectionsImported: int, skipped: int, errors: list<string>} */
    public function toArray(): array
    {
        return [
            'dryRun' => $this->dryRun,
            'pagesImported' => $this->pagesImported,
            'menusImported' => $this->menusImported,
            'sectionsImported' => $this->sectionsImported,
            'skipped' => $this->skipped,
            'errors' => $this->errors,
        ];
    }
}
