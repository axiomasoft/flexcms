<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Writer;

use InvalidArgumentException;

/**
 * Thrown when an EventEnvelope payload digest does not match its RFC 8785 JCS canonical SHA-256 digest.
 */
final class OutboxEnvelopeMismatchException extends InvalidArgumentException {}
