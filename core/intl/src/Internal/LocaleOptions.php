<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Flex\Intl\Locale\Data\LocalePolicy;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LocaleOptions
{
    public function __construct(public LocalePolicy $policy, public int $maxTagLength) {}
}
