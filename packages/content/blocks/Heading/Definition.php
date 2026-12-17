<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blocks\Heading;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.heading', 'schemaVersion' => 1, 'viewContract' => 1, 'slot' => 'main',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 120, 'required' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => [],
            'publicData' => ['required' => ['heading']],
        ];
    }
}
