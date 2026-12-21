<?php

declare(strict_types=1);

namespace Studio\Pickup\Queries;

final readonly class ExpectedSourceDigest
{
    public function __construct(
        public CollectionKey $collectionKey,
        public string $sourceDigest,
    ) {}
}
