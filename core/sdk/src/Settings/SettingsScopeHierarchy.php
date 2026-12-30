<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

/**
 * Defines an ordered settings scope hierarchy from most general to most specific.
 */
interface SettingsScopeHierarchy
{
    /**
     * Ordered scope levels from most general (index 0) to most specific.
     *
     * @return non-empty-list<string>
     */
    public function levels(): array;

    /**
     * Default root scope level name.
     */
    public function defaultLevel(): string;

    /**
     * Whether `$level` is allowed to override a setting defined at `$target`.
     */
    public function canOverride(string $level, string $target): bool;
}
