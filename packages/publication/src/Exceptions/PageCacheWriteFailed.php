<?php

declare(strict_types=1);

namespace Flex\Publication\Exceptions;

use RuntimeException;

/** The verified page can still be served, but a worker must not acknowledge the failed write. */
final class PageCacheWriteFailed extends RuntimeException {}
