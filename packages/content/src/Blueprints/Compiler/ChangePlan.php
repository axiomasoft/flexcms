<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Compiler;

/**
 * Immutable result produced by off-web CompileType from either Git PHP or an imported FormProposal.
 */
final readonly class ChangePlan
{
    /**
     * @param  list<array<string, mixed>>  $diff
     * @param  list<string>  $sqlStatements
     * @param  array<int, array<string, list<string>>>  $formRules
     * @param  array<int, list<string>>  $readableFields
     * @param  list<array<string, mixed>>  $affectedViews
     */
    public function __construct(
        public SchemaSnapshot $lock,
        public string $lockJson,
        public ?string $previousDigest,
        public array $diff,
        public ?string $migrationFilename,
        public ?string $migrationPhp,
        public array $sqlStatements,
        public string $generatedFieldsPhp,
        public array $formRules,
        public array $readableFields,
        public array $affectedViews,
        public string $planDigest,
        public ?string $phpPatch = null,
    ) {}

    public function hasDdl(): bool
    {
        return $this->migrationFilename !== null && $this->sqlStatements !== [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'planDigest' => $this->planDigest,
            'lockDigest' => $this->lock->digest,
            'previousDigest' => $this->previousDigest,
            'diff' => $this->diff,
            'migrationFilename' => $this->migrationFilename,
            'sqlStatements' => $this->sqlStatements,
            'formRules' => $this->formRules,
            'readableFields' => $this->readableFields,
            'affectedViews' => $this->affectedViews,
        ];
    }
}
