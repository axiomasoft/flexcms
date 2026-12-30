<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

use RuntimeException;

/**
 * Thrown when a tenant worker frame encounters a poisoned runtime state (e.g. open TX leak
 * or connection hygiene reset failure) requiring quarantine and immediate exit(75) respawn.
 */
final class RuntimePoisonedException extends RuntimeException {}
