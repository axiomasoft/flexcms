<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\RichText;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.rich-text',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'markdown' => ['type' => 'richtext', 'max' => 20000, 'required' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['markdown'], 'optional' => ['nodes']],
        ];
    }
}
