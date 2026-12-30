<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use RuntimeException;

/**
 * Thrown when a protected state column is mutated outside an authorized StateMachine::fire() scope.
 */
final class DirectStateMutationException extends RuntimeException {}
