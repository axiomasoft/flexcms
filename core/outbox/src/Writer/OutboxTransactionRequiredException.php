<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Writer;

use LogicException;

/**
 * Thrown when transactional outbox persistence is invoked outside an active DB transaction.
 */
final class OutboxTransactionRequiredException extends LogicException {}
