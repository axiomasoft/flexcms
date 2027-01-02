<?php

declare(strict_types=1);

namespace Flex\Blocks\Testimonial;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.testimonial')
            ->fields(
                Field::text('quote', max: 1000)->required(),
                Field::text('author', max: 120)->required(),
                Field::text('role', max: 120),
            );
    }
}
