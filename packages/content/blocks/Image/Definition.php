<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blocks\Image;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.image', 'schemaVersion' => 1, 'viewContract' => 1, 'slot' => 'main',
            'fields' => [
                'image' => ['type' => 'image-use', 'required' => false],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => [],
            'publicData' => ['required' => ['image']],
        ];
    }
}
