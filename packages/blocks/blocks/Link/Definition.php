<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\Link;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.link', 'schemaVersion' => 1, 'viewContract' => 1, 'slot' => 'main',
            'fields' => [
                'link' => ['type' => 'link', 'required' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['link']],
        ];
    }
}
