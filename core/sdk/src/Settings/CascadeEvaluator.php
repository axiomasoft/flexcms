<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

use InvalidArgumentException;

/**
 * Pure settings cascade evaluator. Zero I/O, zero state.
 *
 * Layers are applied from the most general to the most specific level. Layers more specific than
 * the definition's `maxOverrideLevel` are ignored; once a layer is `lockedByParent`, no more
 * specific layer may change the effective value.
 */
final readonly class CascadeEvaluator
{
    private const string GLOBAL_SCOPE_REF = 'global';

    /**
     * @param  list<SettingOverrideLayer>  $layers  Sparse overrides in any order, at most one per level
     * @return array{value: mixed, effective_level: SettingsScopeLevel, effective_scope_ref: string, locked: bool, locked_by_level: ?SettingsScopeLevel}
     *
     * @throws InvalidArgumentException when the layers are not a list of SettingOverrideLayer or two layers share the same level
     */
    #[\NoDiscard]
    public function evaluate(SettingDefinition $definition, array $layers): array
    {
        self::assertLayerList($layers);

        $effectiveValue = $definition->defaultValue;
        $effectiveLevel = SettingsScopeLevel::GLOBAL;
        $effectiveScopeRef = self::GLOBAL_SCOPE_REF;
        $locked = false;
        $lockedByLevel = null;

        /** @var array<int, SettingOverrideLayer> $byLevel */
        $byLevel = [];
        foreach ($layers as $layer) {
            if (isset($byLevel[$layer->level->value])) {
                throw new InvalidArgumentException(sprintf(
                    'CascadeEvaluator received duplicate layers for level %s of setting "%s".',
                    $layer->level->name,
                    $definition->key,
                ));
            }

            $byLevel[$layer->level->value] = $layer;
        }

        ksort($byLevel);

        foreach ($byLevel as $layer) {
            if ($layer->level->value > $definition->maxOverrideLevel->value) {
                continue;
            }

            if ($locked) {
                break;
            }

            $effectiveValue = $layer->value;
            $effectiveLevel = $layer->level;
            $effectiveScopeRef = $layer->scopeRef;

            if ($layer->lockedByParent) {
                $locked = true;
                $lockedByLevel = $layer->level;
            }
        }

        return [
            'value' => $effectiveValue,
            'effective_level' => $effectiveLevel,
            'effective_scope_ref' => $effectiveScopeRef,
            'locked' => $locked,
            'locked_by_level' => $lockedByLevel,
        ];
    }

    /**
     * Runtime guard: list shape and element types are re-checked beyond static typing.
     *
     * @param  array<mixed>  $layers
     */
    private static function assertLayerList(array $layers): void
    {
        if (! array_is_list($layers)) {
            throw new InvalidArgumentException('CascadeEvaluator layers must be a list.');
        }

        foreach ($layers as $layer) {
            if (! $layer instanceof SettingOverrideLayer) {
                throw new InvalidArgumentException('CascadeEvaluator layers must contain only SettingOverrideLayer instances.');
            }
        }
    }
}
