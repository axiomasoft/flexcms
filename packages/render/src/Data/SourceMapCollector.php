<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

use FlexCMS\Render\RenderMode;

/**
 * Preview-only Content Source Map annotator and collector enabling click-to-edit overlays
 * in Studio preview while guaranteeing strictly ZERO extra bytes in {@see RenderMode::Public}.
 */
final readonly class SourceMapCollector
{
    /**
     * Annotates the root opening tag of a rendered block fragment ONLY in `RenderMode::Preview`.
     * Returns the exact unmodified HTML in `RenderMode::Public`.
     */
    public static function annotateHtml(
        string $html,
        RenderMode $mode,
        string $blockKey,
        string $instanceId,
        string $layer,
        string $variant,
    ): string {
        if ($mode !== RenderMode::Preview || $html === '') {
            return $html;
        }

        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $attrs = sprintf(
            ' data-fx-block="%s" data-fx-instance="%s" data-fx-layer="%s" data-fx-variant="%s"',
            $e($blockKey),
            $e($instanceId),
            $e($layer),
            $e($variant),
        );

        $annotated = preg_replace('/^(\s*<[a-zA-Z][a-zA-Z0-9:-]*\b)/', '$1'.$attrs, $html, 1);

        return is_string($annotated) ? $annotated : $html;
    }

    /**
     * Builds a preview-only source-map entry for a block instance.
     *
     * @return array{instanceId: string, blockKey: string, slot: string, layer: string, variant: string, fields: list<string>}
     */
    public static function entry(
        BlockPresentation $block,
        string $layer,
        string $variant,
    ): array {
        $fields = array_map('strval', array_keys(get_object_vars($block->viewData)));
        sort($fields, SORT_STRING);

        return [
            'instanceId' => $block->instanceId,
            'blockKey' => $block->blockKey,
            'slot' => $block->slot,
            'layer' => $layer,
            'variant' => $variant,
            'fields' => $fields,
        ];
    }
}
