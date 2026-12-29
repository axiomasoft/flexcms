<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
interface OperationObserver
{
    /** The operation returned to its caller (committed, unchanged or replayed). */
    public function completed(OperationContext $context): void;

    /** An AfterCommit stage threw; the committed operation stands. */
    public function afterCommitFailed(OperationContext $context, string $stage, Throwable $exception): void;
}
