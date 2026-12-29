<?php

declare(strict_types=1);

namespace Packman\Filament\Internal\Surface;

use Packman\Attributes\Internal;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use WeakMap;

/**
 * WeakMap-backed O(1) hash-set cache for {@see FilamentPanelPlugin} abilities and exclusions.
 *
 * Invalidates automatically when a mutable plugin replaces its ability or exclude array.
 */
#[Internal]
final class PluginLookupCache
{
    /** @var WeakMap<FilamentPanelPlugin, array{abilities: list<string>, set: array<string, true>}>|null */
    private static ?WeakMap $abilitySets = null;

    /** @var WeakMap<FilamentPanelPlugin, array{exclude: array{resources: list<string>, pages: list<string>, widgets: list<string>}, sets: array{resources: array<string, true>, pages: array<string, true>, widgets: array<string, true>}}>|null */
    private static ?WeakMap $excludeSets = null;

    /**
     * @return array<string, true>
     */
    public static function abilitySet(FilamentPanelPlugin $plugin): array
    {
        if (! self::$abilitySets instanceof WeakMap) {
            /** @var WeakMap<FilamentPanelPlugin, array{abilities: list<string>, set: array<string, true>}> $map */
            $map = new WeakMap;
            self::$abilitySets = $map;
        }

        $abilities = $plugin->getAbilities();

        if (self::$abilitySets->offsetExists($plugin)) {
            $cached = self::$abilitySets->offsetGet($plugin);

            if ($cached['abilities'] === $abilities) {
                return $cached['set'];
            }
        }

        $set = array_fill_keys($abilities, true);
        self::$abilitySets->offsetSet($plugin, [
            'abilities' => $abilities,
            'set' => $set,
        ]);

        return $set;
    }

    /**
     * @return array{resources: array<string, true>, pages: array<string, true>, widgets: array<string, true>}
     */
    public static function excludeSet(FilamentPanelPlugin $plugin): array
    {
        if (! self::$excludeSets instanceof WeakMap) {
            /** @var WeakMap<FilamentPanelPlugin, array{exclude: array{resources: list<string>, pages: list<string>, widgets: list<string>}, sets: array{resources: array<string, true>, pages: array<string, true>, widgets: array<string, true>}}> $map */
            $map = new WeakMap;
            self::$excludeSets = $map;
        }

        $exclude = $plugin->getExclude();

        if (self::$excludeSets->offsetExists($plugin)) {
            $cached = self::$excludeSets->offsetGet($plugin);

            if ($cached['exclude'] === $exclude) {
                return $cached['sets'];
            }
        }

        $sets = [
            'resources' => array_fill_keys($exclude['resources'], true),
            'pages' => array_fill_keys($exclude['pages'], true),
            'widgets' => array_fill_keys($exclude['widgets'], true),
        ];

        self::$excludeSets->offsetSet($plugin, [
            'exclude' => $exclude,
            'sets' => $sets,
        ]);

        return $sets;
    }
}
