<?php

declare(strict_types=1);

namespace Flex\Blocks\TextMedia;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.text-media')
            ->fields(
                Field::text('heading', max: 120)->required(),
                Field::text('text', max: 4000)->required(),
                Field::image('image'),
            );
    }
}
