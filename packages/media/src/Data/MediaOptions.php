<?php

declare(strict_types=1);

namespace Flex\Media\Data;

final readonly class MediaOptions
{
    public function __construct(#[\SensitiveParameter] public ?string $signingKey) {}
}
