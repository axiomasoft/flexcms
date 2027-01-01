<?php

declare(strict_types=1);

namespace Flex\Schema\Data;

final readonly class MigrationIndex
{
    public function __construct(
        public string $name,
        public string $table,
        public bool $replaces = false,
    ) {}
}
