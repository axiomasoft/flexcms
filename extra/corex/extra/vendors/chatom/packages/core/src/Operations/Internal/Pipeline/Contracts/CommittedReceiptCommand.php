<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Packman\Attributes\Internal;

/** A command that may require an existing receipt instead of running domain work. */
#[Internal]
interface CommittedReceiptCommand
{
    public function requiresCommittedReceipt(): bool;
}
