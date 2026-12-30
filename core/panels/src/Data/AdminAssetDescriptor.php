<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use InvalidArgumentException;

final readonly class AdminAssetDescriptor
{
    public const string TYPE_SCRIPT = 'script';

    public const string TYPE_STYLE = 'style';

    public function __construct(
        public string $id,
        public string $type,
        public string $source,
        public ?string $integrity = null,
        public bool $cspNonce = true,
        public int $priority = 0,
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('AdminAssetDescriptor id must be non-empty.');
        }
        if (! in_array($type, [self::TYPE_SCRIPT, self::TYPE_STYLE], true)) {
            throw new InvalidArgumentException(sprintf('AdminAssetDescriptor type [%s] must be script or style.', $type));
        }
        if (trim($source) === '') {
            throw new InvalidArgumentException('AdminAssetDescriptor source must be non-empty.');
        }
    }

    /**
     * @return array{
     *     id: string,
     *     type: string,
     *     source: string,
     *     integrity: ?string,
     *     cspNonce: bool,
     *     priority: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'source' => $this->source,
            'integrity' => $this->integrity,
            'cspNonce' => $this->cspNonce,
            'priority' => $this->priority,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $type = $data['type'] ?? null;
        $source = $data['source'] ?? null;

        if (! is_string($id) || ! is_string($type) || ! is_string($source)) {
            throw new InvalidArgumentException('AdminAssetDescriptor array requires string id, type, and source.');
        }

        return new self(
            id: $id,
            type: $type,
            source: $source,
            integrity: isset($data['integrity']) && is_string($data['integrity']) ? $data['integrity'] : null,
            cspNonce: isset($data['cspNonce']) ? (bool) $data['cspNonce'] : true,
            priority: isset($data['priority']) && is_int($data['priority']) ? $data['priority'] : 0,
        );
    }
}
