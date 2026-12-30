<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

use InvalidArgumentException;

/**
 * Thrown when a retried idempotency key presents a divergent JCS input digest.
 */
final class CustodyDigestMismatchException extends InvalidArgumentException {}
