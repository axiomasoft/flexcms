<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\FaqAccordion;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.faq',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 120, 'nullable' => true],
                'items' => ['type' => 'list', 'maxItems' => 50, 'required' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['items'], 'optional' => ['heading']],
        ];
    }
}
