<?php

declare(strict_types=1);

namespace Chatom\Testkit;

function fakeId(string $label): string
{
    $hash = md5($label);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hash, 0, 8),
        substr($hash, 8, 4),
        substr($hash, 12, 4),
        substr($hash, 16, 4),
        substr($hash, 20, 12),
    );
}
