<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Components;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Steps\V1;
use Packman\Attributes\Internal;

/** Registry of applied schema steps: application-wide, so it lives in the default space only. */
#[Internal]
final class RegistrySchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'registry';
    }

    public function tables(): array
    {
        return ['schema_registry'];
    }

    public function steps(): array
    {
        return ['2026_10_20_000001_create_schema_registry' => V1\CreateSchemaRegistry::class];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $space->isDefault;
    }
}
