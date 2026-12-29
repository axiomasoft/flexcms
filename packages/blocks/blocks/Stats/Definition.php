<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\Stats;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.stats',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'items' => ['type' => 'list', 'maxItems' => 12, 'required' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['items']],
        ];
    }
}
