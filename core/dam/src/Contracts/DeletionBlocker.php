<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;

interface DeletionBlocker
{
    /** @return list<string> */
    public function blockingReasons(ExecutionContext $ctx, string $fileId): array;
}
