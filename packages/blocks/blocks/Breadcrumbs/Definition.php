<?php

declare(strict_types=1);

namespace Flex\Blocks\Breadcrumbs;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.breadcrumbs')
            ->fields(
                Field::list('items', max: 16)->required(),
            );
    }
}
