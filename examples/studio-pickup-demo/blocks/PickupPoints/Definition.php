<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Blocks\PickupPoints;

use Examples\PickupDemo\Queries\ListPickupPoints;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'studio.pickup-points',
            'schemaVersion' => 1,
            'schemaRef' => 'pickup-points-v1',
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'collection' => [
                    'type' => 'choice',
                    'values' => ['city'],
                    'allowedLayers' => ['schema', 'local'],
                    'default' => 'city',
                ],
                'limit' => [
                    'type' => 'integer',
                    'min' => 1,
                    'max' => 12,
                    'allowedLayers' => ['schema', 'theme', 'call', 'shared', 'local', 'locked'],
                    'default' => 2,
                ],
                'afterId' => [
                    'type' => 'text',
                    'max' => 96,
                    'required' => false,
                    'nullable' => true,
                    'allowedLayers' => ['schema', 'local'],
                ],
            ],
            'variants' => [
                'default' => ['view' => 'views/default.blade.php', 'css' => []],
                'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css']],
            ],
            'baseCss' => ['assets/list.css'],
            'requiredSlots' => ['title', 'address'],
            'publicData' => [
                'reader' => ListPickupPoints::class,
                'entityPrefix' => 'point',
                'required' => ['id', 'title', 'address'],
                'optional' => ['district'],
            ],
        ];
    }
}
