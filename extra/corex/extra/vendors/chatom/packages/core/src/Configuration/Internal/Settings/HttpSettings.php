<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Chatom\Spaces\Contracts\SpaceSelector;
use Packman\Attributes\Internal;

#[Internal]
final readonly class HttpSettings
{
    /** @param  class-string<SpaceSelector>  $spaceSelector */
    public function __construct(
        public string $spaceSelector,
    ) {}
}
