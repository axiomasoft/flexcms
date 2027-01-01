<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Support;

use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Cas\ContentScanner;

/** @internal Package composition type. */
#[Internal]
final readonly class ScannerOptions
{
    /** @param class-string<ContentScanner> $driver */
    public function __construct(
        public string $driver,
        public string $endpoint,
        public int $timeoutSeconds,
        public bool $enabledOnUpload,
    ) {}
}
