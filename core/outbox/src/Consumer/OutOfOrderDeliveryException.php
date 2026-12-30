<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Consumer;

use RuntimeException;

/**
 * Explicit out-of-order signal allowing handlers to trigger fenced deferral without burning retry attempts.
 */
final class OutOfOrderDeliveryException extends RuntimeException {}
