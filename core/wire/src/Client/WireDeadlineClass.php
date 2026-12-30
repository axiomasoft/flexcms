<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Client;

enum WireDeadlineClass: int
{
    case Standard = 2_000;
    case Sensitive = 8_000;
}
