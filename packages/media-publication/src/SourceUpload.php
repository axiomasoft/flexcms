<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

final readonly class SourceUpload
{
    public function __construct(
        public string $uploadId,
        public string $purpose,
        public string $name,
        public string $bytes,
    ) {}
}
