<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Data;

use SensitiveParameter;

final readonly class SettingsOptions
{
    /**
     * @param  array<string, string>  $keys
     * @param  list<string>  $envLocked
     */
    public function __construct(
        public string $activeKid,
        #[SensitiveParameter] public array $keys,
        public array $envLocked,
    ) {}
}
