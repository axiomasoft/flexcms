<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Packman\Attributes\Internal;
use Packman\Config\Data\SecretRef;

#[Internal]
final readonly class ReferenceOptions
{
    public function __construct(public string $datasetKey, public SecretRef $cursorSecret) {}
}
