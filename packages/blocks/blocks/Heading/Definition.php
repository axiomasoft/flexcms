<?php

declare(strict_types=1);

namespace Flex\Blocks\Heading;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.heading')
            ->fields(
                Field::text('heading', max: 120)->required(),
                Field::choice('level', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])->default('h2'),
            )
            ->data(optional: ['level']);
    }
}
