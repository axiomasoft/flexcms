<?php

declare(strict_types=1);

namespace Flex\Blocks\RichText;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.rich-text')
            ->fields(
                Field::richText('markdown', max: 20000)->required(),
            )
            ->data(optional: ['nodes']);
    }
}
