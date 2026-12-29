<?php

declare(strict_types=1);

namespace Packman\DevTools\Data\Gates;

use Packman\Attributes\Api;

/** Parsed monorepo configuration loaded from packman.json and schemas/profiles/*.profile.json. */
#[Api(since: '1.0')]
final readonly class MonorepoConfig
{
    /**
     * @param  list<PackageManifest>  $packages
     * @param  array<string, mixed>  $gates
     * @param  array<string, array<string, mixed>>  $profiles
     * @param  array<string, mixed>  $scaffold
     */
    public function __construct(
        public string $name,
        public string $profile,
        public string $php,
        public string $phpstanLevel,
        public int $providerMaxLines,
        public array $packages,
        public array $gates,
        public array $profiles,
        public array $scaffold = [],
    ) {}

    public function errorUrnPrefix(): string
    {
        $prefix = $this->gates['error_urn_prefix'] ?? 'urn:packman:problem:';

        return is_string($prefix) && $prefix !== '' ? $prefix : 'urn:packman:problem:';
    }

    public function disallowInternalCrossImports(): bool
    {
        return (bool) ($this->gates['disallow_internal_cross_imports'] ?? true);
    }

    /** @return list<string> */
    public function customGateClasses(): array
    {
        return self::stringList($this->gates['custom'] ?? null);
    }

    /** @return list<string> */
    public function disabledGateIds(): array
    {
        return self::stringList($this->gates['disabled'] ?? null);
    }

    /** @return list<string>|null */
    public function systemOwnerPackages(): ?array
    {
        if (! array_key_exists('system_owner_packages', $this->gates) || ! is_array($this->gates['system_owner_packages'])) {
            return null;
        }

        return self::stringList($this->gates['system_owner_packages']);
    }

    /** @return list<string>|null */
    public function protectedTablePrefixes(): ?array
    {
        if (! array_key_exists('protected_table_prefixes', $this->gates) || ! is_array($this->gates['protected_table_prefixes'])) {
            return null;
        }

        return self::stringList($this->gates['protected_table_prefixes']);
    }

    /** @return list<string> */
    public function configCompositionExemptSegments(): array
    {
        $section = $this->gates['config_composition'] ?? null;

        if (! is_array($section)) {
            return [];
        }

        return self::stringList($section['exempt_segments'] ?? null);
    }

    /** @return ?array<string, mixed> */
    public function profileConfig(string $profileName): ?array
    {
        return $this->profiles[$profileName] ?? null;
    }

    public function findPackageByName(string $name): ?PackageManifest
    {
        foreach ($this->packages as $package) {
            if ($package->name === $name) {
                return $package;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $items = [];

        foreach ($raw as $entry) {
            if (is_string($entry) && $entry !== '') {
                $items[] = $entry;
            }
        }

        return array_values(array_unique($items));
    }
}
