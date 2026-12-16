<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

final readonly class SourceRef
{
    public function __construct(public string $fileId, public int $version, public string $sha256) {}
}
