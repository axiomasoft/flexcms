<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

enum NodeKind: string
{
    case Page = 'page';
    case Section = 'section';
    case Menu = 'menu';
    case Global = 'global';
}
