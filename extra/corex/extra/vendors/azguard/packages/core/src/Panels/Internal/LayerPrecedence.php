<?php

declare(strict_types=1);

namespace AzGuard\Panels\Internal;

use AzGuard\Exceptions\Plugins\PluginConflictException;
use AzGuard\Tenancy\TenantPolicy;
use BackedEnum;
use Closure;
use Packman\Attributes\Internal;
use ReflectionClass;

/**
 * @internal Layered precedence resolution, plugin conflict detection, structural equality, and value formatting
 * for panel compilation.
 *
 * @phpstan-import-type Record from PanelRecipe
 *
 * @phpstan-type Resolved array{value: mixed, origin: string}
 */
#[Internal]
final class LayerPrecedence
{
    /**
     * The effective value of a scalar setting and its origin, or null when no layer of the recipe sets it.
     *
     * @return Resolved|null
     *
     * @throws PluginConflictException
     */
    public static function resolved(PanelRecipe $recipe, string $setting): ?array
    {
        $records = $recipe->layered($setting);

        return $records === [] ? null : self::pick($recipe->panelId(), $setting, $records);
    }

    /**
     * Resolves one setting across provider, plugin, and configure layers, rejecting disagreeing plugins.
     *
     * @param  non-empty-list<Record>  $records  records of one setting in layer order
     * @return Resolved
     *
     * @throws PluginConflictException
     */
    public static function pick(string $panel, string $setting, array $records): array
    {
        $layers = [PanelRecipe::PROVIDER => [], PanelRecipe::PLUGIN => [], PanelRecipe::CONFIGURE => []];

        foreach ($records as $record) {
            $layers[$record['origin']['kind']][] = $record;
        }

        if ($layers[PanelRecipe::PROVIDER] !== []) {
            return ['value' => end($layers[PanelRecipe::PROVIDER])['value'], 'origin' => PanelRecipe::PROVIDER];
        }

        if ($layers[PanelRecipe::PLUGIN] === []) {
            return ['value' => end($layers[PanelRecipe::CONFIGURE])['value'] ?? null, 'origin' => PanelRecipe::CONFIGURE];
        }

        $byPlugin = [];

        foreach ($layers[PanelRecipe::PLUGIN] as $record) {
            $byPlugin[(string) $record['origin']['plugin']] = $record['value'];
        }

        $first = array_key_first($byPlugin);

        foreach ($byPlugin as $plugin => $value) {
            $same = ($value instanceof TenantPolicy || (is_object($value) && ! $value instanceof Closure))
                ? self::sameValue($value, $byPlugin[$first])
                : $value === $byPlugin[$first];

            if (! $same) {
                throw new PluginConflictException(
                    'Plugins "'.$first.'" and "'.$plugin.'" of panel "'.$panel.'" set "'.$setting.'" to different values ('
                    .self::describe($byPlugin[$first]).' and '.self::describe($value).'): set it in the panel provider.',
                );
            }
        }

        return ['value' => $byPlugin[$first], 'origin' => PanelRecipe::PLUGIN.':'.$first];
    }

    /**
     * Deep structural equality for panel values, option objects, and resolver instances (closures compare by identity).
     */
    public static function sameValue(mixed $left, mixed $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if (is_array($left) && is_array($right)) {
            if (array_keys($left) !== array_keys($right)) {
                return false;
            }

            return array_all($left, static fn (mixed $value, int|string $key): bool => self::sameValue($value, $right[$key]));
        }

        if (! is_object($left) || ! is_object($right) || $left::class !== $right::class || $left instanceof Closure) {
            return false;
        }

        $reflection = new ReflectionClass($left);
        while ($reflection !== false) {
            foreach ($reflection->getProperties() as $property) {
                $leftInit = $property->isInitialized($left);
                $rightInit = $property->isInitialized($right);

                if ($leftInit !== $rightInit) {
                    return false;
                }

                if ($leftInit && ! self::sameValue($property->getValue($left), $property->getValue($right))) {
                    return false;
                }
            }
            $reflection = $reflection->getParentClass();
        }

        return true;
    }

    /**
     * Concise, human-readable representation of a setting value for exception messages.
     */
    public static function describe(mixed $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_scalar($value) || $value === null => (string) json_encode($value),
            default => get_debug_type($value),
        };
    }
}
