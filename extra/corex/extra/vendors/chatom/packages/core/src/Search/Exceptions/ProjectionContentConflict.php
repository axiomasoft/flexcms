<?php

declare(strict_types=1);

namespace Chatom\Search\Exceptions;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ProjectionContentConflict extends RuntimeException {}
