<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

enum NodeKind: string
{
    case Page = 'page';
    case Section = 'section';
    case Menu = 'menu';
    case Global = 'global';
}
