<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

final readonly class ValidatedDocument
{
    /**
     * @param  array<string, array{slot: string, instanceChain: list<string>, placement: Placement}>  $instanceIndex
     */
    public function __construct(
        public DraftDocument $document,
        public string $canonicalHash,
        public array $instanceIndex = [],
    ) {}
}
