<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\FeatureGrid;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.feature-grid',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 120, 'nullable' => true],
                'items' => ['type' => 'list', 'maxItems' => 24, 'required' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['items'], 'optional' => ['heading']],
        ];
    }
}
