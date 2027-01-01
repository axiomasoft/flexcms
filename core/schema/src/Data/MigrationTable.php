<?php

declare(strict_types=1);

namespace Flex\Schema\Data;

/** A physical Laravel identifier bypasses the package's logical table resolver. */
final readonly class MigrationTable
{
    public function __construct(
        public string $name,
        public bool $physical = false,
    ) {}
}
