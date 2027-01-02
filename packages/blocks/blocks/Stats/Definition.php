<?php

declare(strict_types=1);

namespace Flex\Blocks\Stats;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.stats')
            ->fields(
                Field::list('items', max: 12)->required(),
            );
    }
}
