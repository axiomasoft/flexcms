<?php

declare(strict_types=1);

namespace Studio\Pickup\Schema;

use FlexCMS\SchemaTool\CompileType;
use Studio\Pickup\Types\PickupPointType;
use Studio\Pickup\Types\TypeDefinition;

/**
 * Studio facade matching plan/specs/ddl/classes.md (`CompilePickupType::handle`).
 * Delegates directly to off-web FlexCMS\SchemaTool\CompileType.
 */
final readonly class CompilePickupType
{
    public function __construct(
        private CompileType $compiler = new CompileType(),
    ) {}

    /**
     * @param  array<string, mixed>  $previous
     * @param  array<string, string>  $existingPrefixOwners
     * @return array<string, mixed>
     */
    public function handle(
        PickupPointType|TypeDefinition $type,
        array $previous = [],
        array $existingPrefixOwners = [],
    ): array {
        $definition = $type instanceof TypeDefinition ? $type : PickupPointType::describe(2);
        $prevSnapshot = $previous !== [] ? SchemaSnapshot::fromArray($previous) : null;
        $plan = $this->compiler->handle(
            type: $definition,
            previous: $prevSnapshot,
            existingPrefixOwners: $existingPrefixOwners,
        );

        return [
            'lock' => $plan->lock->toArray(),
            'lockJson' => $plan->lockJson,
            'diff' => $plan->diff,
            'migrationFilename' => $plan->migrationFilename,
            'migrationPhp' => $plan->migrationPhp,
            'sqlStatements' => $plan->sqlStatements,
            'generatedFieldsPhp' => $plan->generatedFieldsPhp,
            'formRules' => $plan->formRules,
            'readableFields' => $plan->readableFields,
            'affectedViews' => $plan->affectedViews,
            'planDigest' => $plan->planDigest,
        ];
    }
}
