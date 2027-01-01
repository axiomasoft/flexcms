<?php

declare(strict_types=1);

namespace Flex\Extensions;

final readonly class PackageStoreOptions
{
    public function __construct(
        public string $storageRoot = '',
        public ?string $catalogRoot = null,
        public string $trustFile = '',
    ) {}

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config, string $defaultTrustFile): self
    {
        $storage = is_string($config['storage'] ?? null) ? trim($config['storage']) : '';
        $rawCatalog = is_string($config['catalog'] ?? null) ? trim($config['catalog']) : '';
        $rawTrust = is_string($config['trust'] ?? null) ? trim($config['trust']) : '';

        return new self(
            storageRoot: $storage,
            catalogRoot: $rawCatalog !== '' ? $rawCatalog : null,
            trustFile: $rawTrust !== '' ? $rawTrust : $defaultTrustFile,
        );
    }
}
