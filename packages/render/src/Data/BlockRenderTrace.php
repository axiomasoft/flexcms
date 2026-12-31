<?php

declare(strict_types=1);

namespace Flex\Render\Data;

/**
 * Preview-only trace metadata describing how a block instance resolved its view and assets.
 */
final readonly class BlockRenderTrace
{
    /**
     * @param  list<string>  $assetKeys
     * @param  list<string>  $jsKeys
     */
    public function __construct(
        public string $instanceId,
        public string $blockKey,
        public ?string $requestedVariant,
        public string $layer,
        public string $variant,
        public string $view,
        public bool $fallback,
        public string $sourceHash,
        public array $assetKeys,
        public array $jsKeys = [],
    ) {}

    /**
     * @return array{
     *     instanceId: string,
     *     blockKey: string,
     *     requestedVariant: ?string,
     *     layer: string,
     *     variant: string,
     *     view: string,
     *     fallback: bool,
     *     sourceHash: string,
     *     assetKeys: list<string>,
     *     jsKeys: list<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'instanceId' => $this->instanceId,
            'blockKey' => $this->blockKey,
            'requestedVariant' => $this->requestedVariant,
            'layer' => $this->layer,
            'variant' => $this->variant,
            'view' => $this->view,
            'fallback' => $this->fallback,
            'sourceHash' => $this->sourceHash,
            'assetKeys' => $this->assetKeys,
            'jsKeys' => $this->jsKeys,
        ];
    }
}
