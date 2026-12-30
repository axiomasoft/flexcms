<?php

declare(strict_types=1);

namespace Vaulter\Media\Data\Snapshots;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;

/**
 * Responsive image descriptor containing width-keyed URLs and ready-to-render HTML `srcset`.
 */
#[Api(since: '1.0')]
final readonly class ResponsiveImageSet
{
    /**
     * @param array<int, string> $urlsByWidth sorted ascending by pixel width
     */
    #[Internal]
    public function __construct(
        public ?string $src,
        public array $urlsByWidth,
        public string $focalPointCss = '50.00% 50.00%',
    ) {}

    public function srcset(): ?string
    {
        if ($this->urlsByWidth === []) {
            return null;
        }

        $urls = $this->urlsByWidth;
        ksort($urls);

        $entries = [];
        foreach ($urls as $width => $url) {
            $entries[] = $url.' '.$width.'w';
        }

        return implode(', ', $entries);
    }

    public function isEmpty(): bool
    {
        return $this->src === null && $this->urlsByWidth === [];
    }
}
