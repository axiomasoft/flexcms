<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Data;

final readonly class ModuleDiscoveryOptions
{
    public const array OFFICIAL_PREFIXES = ['flexcms/'];

    /** @param list<string> $officialPrefixes */
    public function __construct(
        public array $officialPrefixes = self::OFFICIAL_PREFIXES,
    ) {}
}
