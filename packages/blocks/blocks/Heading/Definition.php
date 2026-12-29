<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\Heading;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.heading', 'schemaVersion' => 1, 'viewContract' => 1, 'slot' => 'main',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 120, 'required' => true],
                'level' => ['type' => 'choice', 'values' => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], 'default' => 'h2'],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['heading'], 'optional' => ['level']],
        ];
    }
}
