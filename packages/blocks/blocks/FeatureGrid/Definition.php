<?php

declare(strict_types=1);

namespace Flex\Blocks\FeatureGrid;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.feature-grid')
            ->fields(
                Field::text('heading', max: 120),
                Field::list('items', max: 24)->required(),
            );
    }
}
