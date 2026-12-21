<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class DownloadResult
{
    public function __construct(
        public string $archivePath,
        public int $bytesWritten,
        public string $sha256,
        public string $deliveryRef,
    ) {}
}
