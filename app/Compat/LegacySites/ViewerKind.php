<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

enum ViewerKind: string
{
    case Guest = 'guest';
    case Job = 'job';
    case Staff = 'staff';
}
