<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\TextMedia;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.text-media',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 120, 'required' => true],
                'text' => ['type' => 'text', 'max' => 4000, 'required' => true],
                'image' => ['type' => 'image-use', 'required' => false],
            ],
            'variants' => [
                'default' => ['view' => 'views/default.blade.php', 'css' => []],
            ],
            'baseCss' => ['assets/default.css'],
            'requiredSlots' => ['heading', 'text'],
            'publicData' => ['required' => ['heading', 'text'], 'optional' => ['image']],
        ];
    }
}
