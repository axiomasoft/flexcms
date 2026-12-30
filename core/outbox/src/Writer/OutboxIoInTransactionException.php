<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Writer;

use LogicException;

/**
 * Thrown when external network, Redis, or transport I/O is attempted inside an open DB transaction.
 */
final class OutboxIoInTransactionException extends LogicException {}
