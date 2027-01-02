<?php

declare(strict_types=1);

namespace Flex\Forms\Blocks\Contact;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;

final class Definition
{
    public static function describe(): Block
    {
        return Block::make('forms.contact')
            ->fields(
                Field::text('heading', max: 120)->required(),
            )
            ->data(optional: ['action', 'csrf']);
    }
}
