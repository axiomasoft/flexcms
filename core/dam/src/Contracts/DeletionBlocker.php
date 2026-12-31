<?php

declare(strict_types=1);

namespace Flex\Dam\Contracts;

use Flex\Foundation\Context\ExecutionContext;

interface DeletionBlocker
{
    /** @return list<string> */
    public function blockingReasons(ExecutionContext $ctx, string $fileId): array;
}
