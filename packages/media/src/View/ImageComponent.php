<?php

declare(strict_types=1);

namespace FlexCMS\Media\View;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * Blade `<x-fx-image>` component (K06):
 * Always emits `<img src="...">` (never inline `<svg>`), with explicit dimensions,
 * srcset, lazy/eager loading, and focal-point `object-position`.
 */
final class ImageComponent extends Component
{
    public function __construct(
        public readonly string $src,
        public readonly string $alt = '',
        public readonly ?int $width = null,
        public readonly ?int $height = null,
        public readonly ?string $srcset = null,
        public readonly ?string $sizes = null,
        public readonly string $loading = 'lazy',
        public readonly float $focalX = 0.5,
        public readonly float $focalY = 0.5,
        public readonly ?string $class = null,
    ) {}

    public function objectPosition(): string
    {
        $x = max(0.0, min(1.0, $this->focalX)) * 100;
        $y = max(0.0, min(1.0, $this->focalY)) * 100;

        return sprintf('object-position: %.2f%% %.2f%%;', $x, $y);
    }

    public function safeLoading(): string
    {
        return $this->loading === 'eager' ? 'eager' : 'lazy';
    }

    public function render(): View
    {
        /** @var view-string $name */
        $name = 'flexcms-media::components.image';

        return view($name);
    }
}
