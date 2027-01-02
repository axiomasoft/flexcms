<?php

declare(strict_types=1);

namespace Flex\Blocks\Group;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.group')
            ->fields(
                Field::text('label', max: 120)->default(''),
            )
            ->children('main')
            ->data(optional: ['slots'])
            ->decorative();
    }
}
