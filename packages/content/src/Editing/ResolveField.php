<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Exceptions\ContentException;

final class ResolveField
{
    /** @var list<string> */
    public const array LAYER_ORDER = ['locked', 'local', 'shared', 'call', 'theme', 'schema'];

    /**
     * Resolves a field across C4 source layers from strongest to weakest.
     * Preserves explicit null, false, 0, and [] while continuing search only on missing keys.
     *
     * @param  array<string, array<string, mixed>>  $layers
     * @param  callable(mixed): bool  $accepts
     * @return array{present: true, value: mixed, source: string, locked: bool}|array{present: false}
     */
    public function handle(string $field, array $layers, callable $accepts): array
    {
        foreach (self::LAYER_ORDER as $source) {
            if (! array_key_exists($source, $layers) || ! array_key_exists($field, $layers[$source])) {
                continue;
            }
            $values = $layers[$source];

            $value = $values[$field];
            if (! $accepts($value)) {
                throw new ContentException(
                    'field_out_of_range',
                    422,
                    "field_out_of_range/{$source}/{$field}",
                    [['field' => $field, 'code' => 'field_out_of_range']],
                );
            }

            return [
                'present' => true,
                'value' => $value,
                'source' => $source,
                'locked' => $source === 'locked',
            ];
        }

        return ['present' => false];
    }

    /**
     * Produces full N07 origin explanation including the layer ladder, value after resetting local override,
     * preview comparison (e.g. w1=6 vs w2=8), and diagnostics for shadowed out-of-range values.
     *
     * @param  array<string, array<string, mixed>>  $layers
     * @param  callable(mixed): bool  $accepts
     * @param  array<string, mixed>  $previewShared
     */
    public function explain(
        string $field,
        array $layers,
        callable $accepts,
        array $previewShared = [],
    ): FieldOrigin {
        $effective = $this->handle($field, $layers, $accepts);

        $ladder = [];
        $shadowedViolations = [];
        foreach (self::LAYER_ORDER as $source) {
            $has = array_key_exists($source, $layers) && array_key_exists($field, $layers[$source]);
            $val = $has ? $layers[$source][$field] : null;
            $valid = ! $has || $accepts($val);
            $ladder[$source] = [
                'present' => $has,
                'value' => $val,
                'valid' => $valid,
            ];
            if ($has && ! $valid) {
                $shadowedViolations[] = [
                    'source' => $source,
                    'field' => $field,
                    'value' => $val,
                    'code' => 'shadowed_field_out_of_range',
                ];
            }
        }

        // Compute value after resetting ONLY the local key (for active layers).
        $withoutLocal = $layers;
        if (isset($withoutLocal['local'])) {
            unset($withoutLocal['local'][$field]);
        }
        $afterReset = $this->tryResolve($field, $withoutLocal, $accepts);

        // Compute value after reset against preview shared section (e.g., w2 = 8).
        $afterResetPreview = null;
        if ($previewShared !== []) {
            $previewLayers = $withoutLocal;
            $previewLayers['shared'] = $previewShared;
            $afterResetPreview = $this->tryResolve($field, $previewLayers, $accepts);
        }

        return new FieldOrigin(
            field: $field,
            present: $effective['present'],
            value: $effective['present'] ? $effective['value'] : null,
            source: $effective['present'] ? $effective['source'] : null,
            locked: $effective['present'] && $effective['locked'],
            hasLocalOverride: $ladder['local']['present'],
            ladder: $ladder,
            afterReset: $afterReset,
            afterResetPreview: $afterResetPreview,
            shadowedViolations: $shadowedViolations,
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $layers
     * @param  callable(mixed): bool  $accepts
     * @return array{present: bool, value?: mixed, source?: string, locked?: bool, error?: string}
     */
    private function tryResolve(string $field, array $layers, callable $accepts): array
    {
        try {
            return $this->handle($field, $layers, $accepts);
        } catch (ContentException $e) {
            return [
                'present' => true,
                'error' => $e->getMessage(),
            ];
        }
    }
}
