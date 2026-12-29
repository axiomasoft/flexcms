<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\CtaBanner;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.cta',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 160, 'required' => true],
                'text' => ['type' => 'text', 'max' => 500, 'nullable' => true],
                'buttonLabel' => ['type' => 'text', 'max' => 80, 'required' => true],
                'buttonHref' => ['type' => 'url', 'required' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['heading', 'buttonLabel', 'buttonHref'], 'optional' => ['text']],
        ];
    }
}
