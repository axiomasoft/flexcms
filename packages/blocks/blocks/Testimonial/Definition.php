<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\Testimonial;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.testimonial',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'quote' => ['type' => 'text', 'max' => 1000, 'required' => true],
                'author' => ['type' => 'text', 'max' => 120, 'required' => true],
                'role' => ['type' => 'text', 'max' => 120, 'nullable' => true],
            ],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['quote', 'author'], 'optional' => ['role']],
        ];
    }
}
