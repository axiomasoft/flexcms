<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class RevisionKey
{
    public function __construct(
        public DocumentKey $document,
        public int $revision,
    ) {
        if ($revision < 1) {
            throw new ContentException('invalid_revision', 422, 'Revision number must be >= 1.');
        }
    }

    public function equals(self $other): bool
    {
        return $this->revision === $other->revision
            && $this->document->equals($other->document);
    }

    public function label(NodeKind $kind = NodeKind::Page): string
    {
        $prefix = match ($kind) {
            NodeKind::Page => 'r',
            NodeKind::Section => 'w',
            NodeKind::Menu => 'm',
            NodeKind::Global => 'g',
        };

        return $prefix.$this->revision;
    }

    public function sourceKey(NodeKind $kind = NodeKind::Page): string
    {
        return "{$this->document->nodeId}/{$this->label($kind)}";
    }
}
