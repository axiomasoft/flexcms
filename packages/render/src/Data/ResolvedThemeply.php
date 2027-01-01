<?php

declare(strict_types=1);

namespace Flex\Render\Data;

/** Only verified package metadata may enter the public manifest. Keep local paths private. */
final readonly class ResolvedThemeply
{
    public function __construct(
        public string $package,
        public ThemeplyOptions $source,
        public string $entryFile,
        public string $accent,
    ) {}

    /** @return array{package: string, commit: string, lock: string, export: string, sourceSha256: string} */
    public function manifest(): array
    {
        return [
            'package' => $this->package,
            'commit' => $this->source->commit,
            'lock' => $this->source->lock,
            'export' => $this->source->export,
            'sourceSha256' => $this->source->sourceSha256,
        ];
    }
}
