<?php

declare(strict_types=1);

namespace Flex\Foundation\Settings\Data;

/**
 * Authoritative resolved write flags returned by SettingsSchemaRegistry.
 */
final readonly class ResolvedSettingFlags
{
    public function __construct(
        public bool $isSecret,
        public bool $publicSafe,
        public bool $autoload,
    ) {}

    /**
     * @return array{isSecret: bool, publicSafe: bool, autoload: bool}
     */
    public function toArray(): array
    {
        return [
            'isSecret' => $this->isSecret,
            'publicSafe' => $this->publicSafe,
            'autoload' => $this->autoload,
        ];
    }
}
