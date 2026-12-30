<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use DateTimeImmutable;

final readonly class Revision
{
    public function __construct(
        public RevisionKey $key,
        public int $format,
        public int $schemaVersion,
        public NodeKind $kind,
        public PageBody|SectionBody|MenuBody|GlobalBody $body,
        public string $authorId,
        public string $source,
        public string $documentHash,
        public DateTimeImmutable $createdAt,
    ) {}

    public function toDraftDocument(int $draftVersion = 0): DraftDocument
    {
        return new DraftDocument(
            format: $this->format,
            schemaVersion: $this->schemaVersion,
            kind: $this->kind,
            key: $this->key->document,
            version: $draftVersion,
            baseRevision: $this->key->revision,
            body: $this->body,
        );
    }
}
