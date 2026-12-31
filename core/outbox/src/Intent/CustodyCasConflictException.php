<?php

declare(strict_types=1);

namespace Flex\Outbox\Intent;

use RuntimeException;

/**
 * Thrown when a compare-and-swap finalization on an effect row loses a concurrent race.
 */
final class CustodyCasConflictException extends RuntimeException {}
