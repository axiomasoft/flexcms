<?php

declare(strict_types=1);

namespace Flex\Blocks\Divider;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.divider')
            ->fields(
                Field::choice('style', ['line', 'space', 'accent'])->default('line'),
            );
    }
}
