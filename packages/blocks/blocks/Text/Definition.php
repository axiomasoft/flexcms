<?php

declare(strict_types=1);

namespace Flex\Blocks\Text;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.text')
            ->fields(
                Field::text('text', max: 4000)->required(),
            );
    }
}
