<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Packman\Attributes\Internal;

/** A receipt strategy whose replay path is a read-only projection. */
#[Internal]
interface CommittedReceiptStrategy extends ReceiptStrategy {}
