<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

/**
 * Seven-level workspace settings cascade:
 * `global -> plan_app -> account -> company -> department -> active_role -> user`.
 */
final readonly class CrmSettingsHierarchy implements SettingsScopeHierarchy
{
    /** @var non-empty-list<string> */
    private const array LEVELS = [
        'global',
        'plan_app',
        'account',
        'company',
        'department',
        'active_role',
        'user',
    ];

    public function levels(): array
    {
        return self::LEVELS;
    }

    public function defaultLevel(): string
    {
        return 'global';
    }

    public function canOverride(string $level, string $target): bool
    {
        $levelIndex = array_search($level, self::LEVELS, true);
        $targetIndex = array_search($target, self::LEVELS, true);

        return is_int($levelIndex) && is_int($targetIndex) && $levelIndex >= $targetIndex;
    }
}
