<?php

declare(strict_types=1);

namespace Flex\Render\Data;

/** The package root owns both the export table and the pinned stylesheet. */
final readonly class ThemeplyOptions
{
    /** @param array<string, string> $variants */
    public function __construct(
        public string $path,
        public string $export,
        public string $sourceSha256,
        public string $commit,
        public string $lock,
        public array $variants,
    ) {}
}
