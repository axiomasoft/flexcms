<?php

declare(strict_types=1);

namespace Flex\Render\Data;

use Flex\Render\Enums\BlockProfile;

final readonly class RenderOptions
{
    /** @param list<string> $themes */
    public function __construct(
        public BlockProfile $profile,
        public string $themesPath,
        public array $themes,
    ) {}
}
