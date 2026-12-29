<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Packman\Attributes\Internal;

/** Finite structural equivalence; unsupported SQL always remains unverified. */
#[Internal]
final class ObjectDefinition
{
    /** @param array<string, array<string, mixed>> $columns */
    public static function check(string $sql, array $columns = []): ?string
    {
        return SchemaExpression::normalize($sql, $columns);
    }
}
