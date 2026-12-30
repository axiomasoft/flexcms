<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use InvalidArgumentException;

/**
 * Product-neutral compiled module descriptor consumed by ManifestCompiler (S17).
 */
final readonly class CompiledModuleSpec
{
    /**
     * @param  list<string>  $ownedSchemas
     * @param  list<CompiledOperationSpec>  $operations
     * @param  list<string>  $permissionKeys
     * @param  list<array<string, mixed>>  $eventConsumers
     * @param  list<array<string, mixed>>  $placements
     */
    public function __construct(
        public string $moduleSlug,
        public string $cellId,
        public string $composerPackage,
        public array $ownedSchemas = [],
        public array $operations = [],
        public array $permissionKeys = [],
        public array $eventConsumers = [],
        public array $placements = [],
    ) {
        if (trim($this->moduleSlug) === '') {
            throw new InvalidArgumentException('CompiledModuleSpec moduleSlug must not be empty.');
        }

        if (trim($this->cellId) === '') {
            throw new InvalidArgumentException('CompiledModuleSpec cellId must not be empty.');
        }

        if (trim($this->composerPackage) === '') {
            throw new InvalidArgumentException('CompiledModuleSpec composerPackage must not be empty.');
        }
    }
}
