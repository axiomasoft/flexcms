<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Packman\Attributes\Internal;

/** A receipt gate that fails closed for commands requiring an existing receipt. */
#[Internal]
interface CommittedReceiptGate extends ReceiptGate {}
