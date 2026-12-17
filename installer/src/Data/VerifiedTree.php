<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class VerifiedTree
{
    /**
     * @param  array<string, string>  $fileDigests
     */
    public function __construct(
        public string $attemptDir,
        public string $treeDir,
        public string $releaseId,
        public string $manifestDigest,
        public string $artifactDigest,
        public string $treeDigest,
        public int $fileCount,
        public int $totalBytes,
        public array $fileDigests,
    ) {}
}
