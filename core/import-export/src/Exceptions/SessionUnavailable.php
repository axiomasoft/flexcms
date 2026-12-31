<?php

declare(strict_types=1);

namespace Flex\ImportExport\Exceptions;

use Packman\Attributes\Api;
use RuntimeException;

#[Api(since: '1.0')]
final class SessionUnavailable extends RuntimeException {}
