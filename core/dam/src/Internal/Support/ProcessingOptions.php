<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Support;

use Flex\Dam\Enums\ImageDriver;
use Packman\Attributes\Internal;

/** @internal Package composition type. */
#[Internal]
final readonly class ProcessingOptions
{
    public function __construct(
        public ImageDriver $driver,
        public string $vipsBinary,
        public string $baseUrl,
        #[\SensitiveParameter] public string $keyHex,
        #[\SensitiveParameter] public string $saltHex,
    ) {}
}
