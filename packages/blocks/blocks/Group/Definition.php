<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\Group;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'core.group', 'schemaVersion' => 1, 'viewContract' => 1, 'slot' => 'main',
            'childSlots' => ['main'],
            'requiredSlots' => ['label'],
            'fields' => ['label' => ['type' => 'text', 'max' => 120, 'default' => '']],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => ['assets/default.css'],
            'publicData' => ['required' => ['label'], 'decorative' => true],
        ];
    }
}
