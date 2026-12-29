<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Exact ranking cursor key. A PHP float re-encoded through JSON is not a stable
 * keyset boundary (DATA-RANK). The stored key is a fixed-width decimal of
 * score + bias, so byte order matches numeric order and the cursor repeats the
 * same characters the feed returned.
 */
#[Internal]
final class ForumRankKey
{
    public const int SCALE = 8;

    /**
     * Shift every finite score into a positive fixed-width field. Ranking scores
     * stay far inside this range; the bias is not a product limit.
     */
    private const int BIAS = 100_000_000_000;

    public static function zero(): string
    {
        return self::fromFloat(0.0);
    }

    public static function fromFloat(float $score): string
    {
        $width = 12 + 1 + self::SCALE;

        return sprintf('%0'.$width.'.'.self::SCALE.'F', $score + self::BIAS);
    }
}
