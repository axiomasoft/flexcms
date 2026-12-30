<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Snapshots;

use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Immutable editorial snapshot of a generic Blueprint collection captured at a point in time.
 */
final readonly class RecordSnapshot
{
    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $items
     */
    public function __construct(
        public string $revision,
        public string $installationId,
        public string $siteId,
        public string $locale,
        public int $schemaVersion,
        public CollectionKey $collectionKey,
        public array $context,
        public array $items,
        public string $sourceDigest,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $items
     */
    public static function computeDigest(
        string $installationId,
        string $siteId,
        string $locale,
        CollectionKey $key,
        array $context,
        array $items,
    ): string {
        ksort($context, SORT_STRING);
        $canonical = [
            'collection' => $key->toArray(),
            'context' => $context,
            'installationId' => $installationId,
            'items' => $items,
            'locale' => $locale,
            'siteId' => $siteId,
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $items
     */
    public static function capture(
        ExecutionContext $ctx,
        string $locale,
        string $revision,
        CollectionKey $key,
        array $context,
        array $items,
    ): self {
        $siteId = $ctx->scope->scopeId;
        $digest = self::computeDigest($ctx->installationId, $siteId, $locale, $key, $context, $items);

        return new self(
            revision: $revision,
            installationId: $ctx->installationId,
            siteId: $siteId,
            locale: $locale,
            schemaVersion: $key->schemaVersion,
            collectionKey: $key,
            context: $context,
            items: $items,
            sourceDigest: $digest,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'revision' => $this->revision,
            'installationId' => $this->installationId,
            'siteId' => $this->siteId,
            'locale' => $this->locale,
            'schemaVersion' => $this->schemaVersion,
            'collection' => $this->collectionKey->toArray(),
            'context' => $this->context,
            'items' => $this->items,
            'sourceDigest' => $this->sourceDigest,
        ];
    }
}
