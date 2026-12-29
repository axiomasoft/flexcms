<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Services;

use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final class ForumReadInput
{
    public static function slug(?string $slug, bool $canonical = false): void
    {
        if ($slug !== null && ($slug === '' || strlen($slug) > 255 || ! mb_check_encoding($slug, 'UTF-8')
            || ($canonical && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1))) {
            throw new InvalidArgumentException('Forum slug must contain 1..255 UTF-8 bytes and use canonical topic syntax.');
        }
    }

    public static function limit(int $limit, int $maximum = 100): void
    {
        if ($limit < 1 || $limit > min(100, $maximum)) {
            throw new InvalidArgumentException('Forum page limit must be in 1..'.min(100, $maximum).'.');
        }
    }
}
