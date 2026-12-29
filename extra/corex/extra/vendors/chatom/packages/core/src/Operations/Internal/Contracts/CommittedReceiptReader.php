<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Contracts;

use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/** Reads an existing committed receipt inside the caller's transaction without claiming or resuming it. */
#[Internal]
interface CommittedReceiptReader
{
    public function readCommitted(Space $space, ReceiptIntent $intent): ReceiptResult;
}
