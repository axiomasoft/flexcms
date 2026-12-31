<?php

declare(strict_types=1);

namespace Flex\Outbox\Intent;

use LogicException;

/**
 * Thrown on forbidden IntentState transitions (such as submitting -> pending).
 */
final class InvalidIntentTransitionException extends LogicException {}
