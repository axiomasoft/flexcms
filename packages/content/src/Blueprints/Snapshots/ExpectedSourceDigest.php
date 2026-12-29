<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Snapshots;

final readonly class ExpectedSourceDigest
{
    public function __construct(
        public CollectionKey $collectionKey,
        public string $sourceDigest,
    ) {}
}
