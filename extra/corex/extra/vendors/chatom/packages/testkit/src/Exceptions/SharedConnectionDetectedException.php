<?php

declare(strict_types=1);

namespace Chatom\Testkit\Exceptions;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SharedConnectionDetectedException extends RuntimeException {}
