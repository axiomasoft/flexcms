<?php

declare(strict_types=1);

namespace Flex\AdminKit\Data;

final readonly class PanelBrand
{
    public function __construct(
        public string $name = 'FlexCMS',
        public ?string $color = null,
    ) {}
}
