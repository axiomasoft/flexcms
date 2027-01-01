<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Packman\Attributes\Internal;

#[Internal]
final readonly class MoneyOptions
{
    public function __construct(public string $metadataVersion, public int $batchLimit) {}
}
