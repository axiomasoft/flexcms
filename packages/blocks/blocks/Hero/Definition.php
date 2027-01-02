<?php

declare(strict_types=1);

namespace Flex\Blocks\Hero;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('core.hero')
            ->fields(
                Field::text('eyebrow', max: 80),
                Field::text('heading', max: 160)->required(),
                Field::text('subtitle', max: 500),
                Field::text('ctaLabel', max: 80),
                Field::url('ctaHref'),
                Field::image('image'),
            );
    }
}
