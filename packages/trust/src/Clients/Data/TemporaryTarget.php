<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Clients\Data;

final readonly class TemporaryTarget
{
    public function __construct(
        public string $attemptDir,
        public string $archivePath,
        public int $maxBytes,
        public int $timeoutSeconds = 30,
    ) {}
}
