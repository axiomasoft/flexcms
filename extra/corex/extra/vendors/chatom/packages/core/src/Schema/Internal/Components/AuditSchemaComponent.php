<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Components;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Steps\V1;
use Packman\Attributes\Internal;

/** Operator audit log: application-wide, so it lives in the default space only. */
#[Internal]
final class AuditSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'audit';
    }

    public function tables(): array
    {
        return ['audit_records'];
    }

    public function steps(): array
    {
        return ['2026_10_01_000010_create_audit_records' => V1\CreateAuditRecords::class];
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
