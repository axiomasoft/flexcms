<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Packman\Attributes\Internal;

#[Internal]
final readonly class FormattingOptions
{
    public function __construct(public bool $icuEnabled) {}
}
