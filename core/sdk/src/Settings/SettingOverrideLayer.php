<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

use InvalidArgumentException;

/**
 * Sparse override of one setting at one cascade level for one scope (SDK contract).
 *
 * `lockedByParent === true` freezes the value for every more specific level below this one.
 */
final readonly class SettingOverrideLayer
{
    /**
     * @throws InvalidArgumentException when the scope reference is empty
     */
    public function __construct(
        public SettingsScopeLevel $level,
        public string $scopeRef,
        public mixed $value,
        public bool $lockedByParent = false,
    ) {
        if ($scopeRef === '') {
            throw new InvalidArgumentException('SettingOverrideLayer scopeRef must not be empty.');
        }
    }
}
