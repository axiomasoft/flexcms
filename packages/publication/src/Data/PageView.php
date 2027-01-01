<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Render\Data\BlockPresentation;
use Flex\Render\Data\BlockRegistry;

/**
 * Typed public page resolution DTO produced by ResolvePage and consumed by
 * ReadPublishedPage (Blade HTML) and PageMapper / ReadPage (HTTP v1 JSON).
 */
final readonly class PageView
{
    /** @var list<int> */
    public const array REDIRECT_STATUSES = [301, 302, 307, 308];

    public ?int $releaseNo;

    public ?string $releaseLabel;

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $seo
     * @param  list<array{menuId: string, label: string, href: string, targetNodeId: ?string, openInNewTab?: bool, children?: list<array{label: string, href: string, targetNodeId: ?string, openInNewTab?: bool}>}>  $menu
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, array<string, mixed>>  $entities
     * @param  list<BlockPresentation>  $presentations
     * @param  list<string>  $closedFields
     * @param  array<string, mixed>  $pinnedManifestAssets
     * @param  array<string, array<string, mixed>>  $globals
     */
    public function __construct(
        public int $status,
        public string $code,
        public array $headers,
        public ?int $generation = null,
        public ?string $generationLabel = null,
        public ?string $manifestHash = null,
        public ?string $nodeId = null,
        public ?string $locale = null,
        public ?int $revision = null,
        public ?string $revisionLabel = null,
        public ?string $owner = null,
        public ?string $target = null,
        public ?string $location = null,
        public string $canonical = '',
        public string $canonicalPath = '',
        public array $seo = [],
        public array $menu = [],
        public string $release = '',
        public string $theme = '',
        public array $blocks = [],
        public array $entities = [],
        public array $presentations = [],
        public ?BlockRegistry $pinnedRegistry = null,
        public ?string $cacheKey = null,
        public bool $cacheHit = false,
        public array $closedFields = [],
        public array $pinnedManifestAssets = [],
        public array $globals = [],
        public bool $privateResponse = false,
    ) {
        $this->releaseNo = $generation;
        $this->releaseLabel = $generationLabel ?? ($generation !== null ? 'r'.$generation : null);
    }

    /** Return a key only after the store has acknowledged this projection. */
    public function withCacheKey(string $key): self
    {
        return \clone($this, ['cacheKey' => $key]);
    }

    /** @param list<BlockPresentation> $presentations */
    public function withPresentations(array $presentations): self
    {
        return \clone($this, ['presentations' => $presentations]);
    }

    /**
     * Runtime disables class deserialization for every persistent cache driver. Only plain
     * presentation data travels between workers. A custom object needs a live renderer.
     *
     * @return ?array<array-key, mixed>
     */
    public function cachePayload(): ?array
    {
        $fields = get_object_vars($this);
        unset($fields['releaseNo'], $fields['releaseLabel'], $fields['pinnedRegistry'], $fields['cacheHit']);
        $fields['presentations'] = [];
        foreach ($this->presentations as $block) {
            if ($block->viewData::class !== \stdClass::class) {
                return null;
            }
            $fields['presentations'][] = [
                'instanceId' => $block->instanceId, 'blockKey' => $block->blockKey, 'variant' => $block->variant,
                'slot' => $block->slot, 'viewData' => get_object_vars($block->viewData),
            ];
        }

        return self::portable($fields) ? $fields : null;
    }

    private static function portable(mixed $value): bool
    {
        if (! is_array($value)) {
            return $value === null || is_scalar($value);
        }

        return array_all($value, self::portable(...));
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromCache(array $fields, BlockRegistry $registry): ?self
    {
        if (! is_array($fields['presentations'] ?? null)) {
            return null;
        }
        foreach ($fields['presentations'] as $i => $block) {
            if (! is_array($block) || ! is_array($block['viewData'] ?? null)
                || ! is_string($block['instanceId'] ?? null) || ! is_string($block['blockKey'] ?? null)
                || ! is_string($block['slot'] ?? null) || (isset($block['variant']) && ! is_string($block['variant']))) {
                return null;
            }
            $fields['presentations'][$i] = new BlockPresentation(
                $block['instanceId'], $block['blockKey'], $block['variant'] ?? null, $block['slot'], (object) $block['viewData'],
            );
        }
        $fields['pinnedRegistry'] = $registry;
        $fields['cacheHit'] = true;

        try {
            return new self(...$fields);
        } catch (\Error) {
            // Missing or incompatible fields after a deployment are a miss.
            return null;
        }
    }

    public function isRedirect(): bool
    {
        return in_array($this->status, self::REDIRECT_STATUSES, true);
    }

    /** @return array<string, mixed> */
    public function toProjection(): array
    {
        return [
            'status' => $this->status,
            'code' => $this->code,
            'releaseNo' => $this->releaseNo,
            'releaseLabel' => $this->releaseLabel,
            'manifestHash' => $this->manifestHash,
            'documentId' => $this->nodeId,
            'locale' => $this->locale,
            'revision' => $this->revision,
            'revisionLabel' => $this->revisionLabel,
            'owner' => $this->owner,
            'target' => $this->target,
            'location' => $this->location,
            'canonical' => $this->canonical,
            'canonicalPath' => $this->canonicalPath,
            'seo' => $this->seo,
            'menu' => $this->menu,
            'globals' => $this->globals,
            'release' => $this->release,
            'theme' => $this->theme,
            'blocks' => $this->blocks,
            'entities' => $this->entities,
        ];
    }
}
