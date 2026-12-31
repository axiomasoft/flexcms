<?php

declare(strict_types=1);

namespace Flex\Scheduler\Internal;

use Packman\Attributes\Internal;
use RuntimeException;

#[Internal]
final class WakeupClaimLost extends RuntimeException {}
