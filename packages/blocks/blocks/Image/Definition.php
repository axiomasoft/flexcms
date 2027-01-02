<?php

declare(strict_types=1);

namespace Flex\Blocks\Image;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.image')
            ->fields(
                Field::image('image'),
            )
            ->data(required: ['image']);
    }
}
