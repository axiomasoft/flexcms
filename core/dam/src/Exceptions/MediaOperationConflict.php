<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Exceptions;

use Packman\Attributes\Api;
use RuntimeException;

#[Api(since: '1.0')]
final class MediaOperationConflict extends RuntimeException {}
