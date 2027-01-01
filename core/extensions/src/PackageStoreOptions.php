<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Packman\Config\Laravel\ConfigurationValidator;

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
        $errors = new ConfigurationValidator;
        $errors->rejectUnknownKeys($config, ['storage', 'catalog', 'trust'], 'flex-extensions');
        $storage = self::path($config['storage'] ?? null, 'storage', $errors);
        $catalog = self::path($config['catalog'] ?? null, 'catalog', $errors);
        $trust = self::path($config['trust'] ?? null, 'trust', $errors);
        $errors->failIfAny();

        return new self($storage ?? '', $catalog, $trust ?? $defaultTrustFile);
    }

    private static function path(mixed $value, string $key, ConfigurationValidator $errors): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || str_contains($value, "\0")) {
            $errors->add('flex-extensions.'.$key, 'must be a path string or null');

            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
