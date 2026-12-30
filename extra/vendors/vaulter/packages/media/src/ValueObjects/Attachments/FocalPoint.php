<?php

declare(strict_types=1);

namespace Vaulter\Media\ValueObjects\Attachments;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Normalized focal point coordinate on an image (`0.0` = left/top, `0.5` = center, `1.0` = right/bottom).
 */
#[Api(since: '1.0')]
final readonly class FocalPoint
{
    public function __construct(
        public float $x,
        public float $y,
    ) {
        if (!is_finite($x) || $x < 0.0 || $x > 1.0) {
            throw new InvalidArgumentException('FocalPoint x coordinate must be between 0.0 and 1.0.');
        }

        if (!is_finite($y) || $y < 0.0 || $y > 1.0) {
            throw new InvalidArgumentException('FocalPoint y coordinate must be between 0.0 and 1.0.');
        }
    }

    public static function center(): self
    {
        return new self(0.5, 0.5);
    }

    public static function fromNullable(float|string|null $x, float|string|null $y): ?self
    {
        if ($x === null || $y === null) {
            return null;
        }

        return new self((float) $x, (float) $y);
    }

    /** CSS `object-position` percentage string, e.g. `50.00% 30.00%`. */
    public function cssPosition(): string
    {
        return sprintf('%.2f%% %.2f%%', $this->x * 100.0, $this->y * 100.0);
    }

    /** Canonical fixed-precision key for conversion spec hashing. */
    public function canonicalKey(): string
    {
        return sprintf('%.4f,%.4f', $this->x, $this->y);
    }

    public function equals(?self $other): bool
    {
        if ($other === null) {
            return false;
        }

        return $this->canonicalKey() === $other->canonicalKey();
    }
}
