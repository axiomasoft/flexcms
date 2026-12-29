<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\Divider;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.divider',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'style' => ['type' => 'choice', 'values' => ['line', 'space', 'accent'], 'default' => 'line'],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['style']],
        ];
    }
}
