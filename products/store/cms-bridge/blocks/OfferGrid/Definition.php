<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Blocks\OfferGrid;

use FlexStore\Core\Queries\ListOffers;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'store.offer-grid',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'limit' => [
                    'type' => 'integer',
                    'min' => 1,
                    'max' => 24,
                    'allowedLayers' => ['schema', 'local'],
                    'default' => 8,
                ],
            ],
            'variants' => [
                'default' => ['view' => 'views/default.blade.php', 'css' => []],
                'compact' => ['view' => 'views/compact.blade.php', 'css' => []],
            ],
            'baseCss' => [],
            'publicData' => [
                'reader' => ListOffers::class,
                'entityPrefix' => 'offer',
                'required' => ['variantId', 'title', 'price', 'available'],
            ],
        ];
    }
}
