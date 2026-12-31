<?php

declare(strict_types=1);

namespace Flex\Render\Data;

/**
 * Typed selected view entry emitted by RenderPage and consumed by CollectAssets.
 */
final readonly class SelectedViewEntry
{
    /**
     * @param  list<string>  $assetKeys
     * @param  list<string>  $jsKeys
     */
    public function __construct(
        public string $instanceId,
        public string $blockKey,
        public string $layer,
        public string $variant,
        public array $assetKeys,
        public array $jsKeys = [],
    ) {}

    /**
     * @param  array{
     *     instanceId: string,
     *     blockKey: string,
     *     layer: string,
     *     variant: string,
     *     assetKeys: list<string>,
     *     jsKeys?: list<string>
     * }  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            instanceId: $data['instanceId'],
            blockKey: $data['blockKey'],
            layer: $data['layer'],
            variant: $data['variant'],
            assetKeys: $data['assetKeys'],
            jsKeys: $data['jsKeys'] ?? [],
        );
    }

    /**
     * @return array{
     *     instanceId: string,
     *     blockKey: string,
     *     layer: string,
     *     variant: string,
     *     assetKeys: list<string>,
     *     jsKeys: list<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'instanceId' => $this->instanceId,
            'blockKey' => $this->blockKey,
            'layer' => $this->layer,
            'variant' => $this->variant,
            'assetKeys' => $this->assetKeys,
            'jsKeys' => $this->jsKeys,
        ];
    }
}
