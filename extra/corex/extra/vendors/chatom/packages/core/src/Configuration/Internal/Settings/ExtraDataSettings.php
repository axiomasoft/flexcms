<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class ExtraDataSettings
{
    public function __construct(
        public bool $enabled,
    ) {}

}
