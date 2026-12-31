<?php

declare(strict_types=1);

namespace Flex\Render\Data;

/**
 * Immutable result of resolving a block view variant across site-bound layers.
 */
final readonly class ResolvedVariant
{
    public function __construct(
        public string $layer,
        public string $variant,
        public string $view,
        public bool $fallback,
    ) {}

    /**
     * @return array{layer: string, variant: string, view: string, fallback: bool}
     */
    public function toArray(): array
    {
        return [
            'layer' => $this->layer,
            'variant' => $this->variant,
            'view' => $this->view,
            'fallback' => $this->fallback,
        ];
    }
}
