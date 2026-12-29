<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\Hero;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.hero',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'eyebrow' => ['type' => 'text', 'max' => 80, 'nullable' => true],
                'heading' => ['type' => 'text', 'max' => 160, 'required' => true],
                'subtitle' => ['type' => 'text', 'max' => 500, 'nullable' => true],
                'ctaLabel' => ['type' => 'text', 'max' => 80, 'nullable' => true],
                'ctaHref' => ['type' => 'url', 'nullable' => true],
                'image' => ['type' => 'image-use', 'nullable' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['heading'], 'optional' => ['eyebrow', 'subtitle', 'ctaLabel', 'ctaHref', 'image']],
        ];
    }
}
