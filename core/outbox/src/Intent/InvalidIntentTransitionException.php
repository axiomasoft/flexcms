<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

use LogicException;

/**
 * Thrown on forbidden IntentState transitions (such as submitting -> pending).
 */
final class InvalidIntentTransitionException extends LogicException {}
