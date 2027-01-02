<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Blocks\PickupPoints;

use Examples\PickupDemo\Queries\ListPickupPoints;
use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('studio.pickup-points')
            ->schemaRef('pickup-points-v1')
            ->fields(
                Field::choice('collection', ['city'])->default('city')->layers('schema', 'local'),
                Field::integer('limit', min: 1, max: 12)->default(2)->layers('schema', 'theme', 'call', 'shared', 'local', 'locked'),
                Field::text('afterId', max: 96)->layers('schema', 'local'),
            )
            ->reads(ListPickupPoints::class, as: 'point', required: ['id', 'title', 'address'], optional: ['district'])
            ->mustShow('title', 'address')
            ->variant('compact', css: ['assets/compact.css'])
            ->css('assets/list.css');
    }
}
