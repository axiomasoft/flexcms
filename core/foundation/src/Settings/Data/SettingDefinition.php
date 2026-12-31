<?php

declare(strict_types=1);

namespace Flex\Foundation\Settings\Data;

use InvalidArgumentException;

/**
 * Immutable security and scoping metadata for a registered setting key.
 */
final readonly class SettingDefinition
{
    /**
     * @param  list<string>|null  $allowedLevels
     */
    public function __construct(
        public bool $isSecret,
        public bool $publicSafe,
        public bool $autoload,
        public ?array $allowedLevels,
        public bool $envLocked,
    ) {
        if ($this->isSecret && $this->publicSafe) {
            throw new InvalidArgumentException('A setting definition cannot be both secret and public_safe.');
        }

        if ($this->isSecret && $this->autoload) {
            throw new InvalidArgumentException('A setting definition cannot be both secret and autoload.');
        }
    }

    public function allowsScope(string $scopeType): bool
    {
        if ($this->allowedLevels === null) {
            return true;
        }

        return in_array($scopeType, $this->allowedLevels, true);
    }
}
