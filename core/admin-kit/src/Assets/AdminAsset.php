<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Assets;

use InvalidArgumentException;

final readonly class AdminAsset
{
    public const string TYPE_SCRIPT = 'script';

    public const string TYPE_STYLE = 'style';

    /**
     * @param  list<string>  $panelIds
     */
    public function __construct(
        public string $moduleId,
        public string $id,
        public string $type,
        public string $source,
        public array $panelIds = ['admin'],
        public bool $cspNonce = true,
        public int $priority = 0,
    ) {
        if (trim($moduleId) === '') {
            throw new InvalidArgumentException('AdminAsset moduleId must be non-empty.');
        }
        if (trim($id) === '') {
            throw new InvalidArgumentException('AdminAsset id must be non-empty.');
        }
        if (! in_array($type, [self::TYPE_SCRIPT, self::TYPE_STYLE], true)) {
            throw new InvalidArgumentException(sprintf('AdminAsset type [%s] must be script or style.', $type));
        }
        if (trim($source) === '') {
            throw new InvalidArgumentException('AdminAsset source must be non-empty.');
        }
    }

    /**
     * @param  list<string>  $panelIds
     */
    public static function script(
        string $moduleId,
        string $id,
        string $source,
        array $panelIds = ['admin'],
        bool $cspNonce = true,
        int $priority = 0,
    ): self {
        return new self(
            moduleId: $moduleId,
            id: $id,
            type: self::TYPE_SCRIPT,
            source: $source,
            panelIds: $panelIds,
            cspNonce: $cspNonce,
            priority: $priority,
        );
    }

    /**
     * @param  list<string>  $panelIds
     */
    public static function style(
        string $moduleId,
        string $id,
        string $source,
        array $panelIds = ['admin'],
        bool $cspNonce = true,
        int $priority = 0,
    ): self {
        return new self(
            moduleId: $moduleId,
            id: $id,
            type: self::TYPE_STYLE,
            source: $source,
            panelIds: $panelIds,
            cspNonce: $cspNonce,
            priority: $priority,
        );
    }
}
