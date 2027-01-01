<?php

declare(strict_types=1);

namespace Flex\Schema\Data;

use Flex\Schema\Enums\MigrationIssueCode;

final readonly class MigrationIssue
{
    public function __construct(
        public MigrationIssueCode $code,
        public string $message,
        public string $detail = '',
    ) {}
}
