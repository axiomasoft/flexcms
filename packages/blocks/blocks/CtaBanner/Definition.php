<?php

declare(strict_types=1);

namespace Flex\Blocks\CtaBanner;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.cta')
            ->fields(
                Field::text('heading', max: 160)->required(),
                Field::text('text', max: 500),
                Field::text('buttonLabel', max: 80)->required(),
                Field::url('buttonHref')->required(),
            );
    }
}
