<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Discovery;

use Flex\Foundation\Modules\Data\ModuleDiscoveryOptions;
use Flex\Foundation\Modules\Data\ModulePackage;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Packman\Modules\Contracts\Definition\ModuleClassSource;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use UnexpectedValueException;

/**
 * Inventory Composer metadata once per application. Packman only needs definition
 * classes at boot, so keep expensive operation reflection in the offline compiler.
 */
final class ModuleInventory implements ModuleClassSource
{
    public const string BUNDLED = 'flex.modules.bundled';

    /** @var list<ModulePackage>|null */
    private ?array $packages = null;

    /** @param iterable<mixed> $bundled Laravel resolves tagged definitions lazily. */
    public function __construct(
        private readonly ?string $installedJsonPath = null,
        private readonly ?string $basePath = null,
        private readonly ModuleDiscoveryOptions $options = new ModuleDiscoveryOptions,
        private readonly iterable $bundled = [],
    ) {}

    /** @return list<class-string<ModuleDefinition>> */
    public function moduleClasses(): array
    {
        return array_map(static fn (ModulePackage $package): string => $package->class, $this->packages());
    }

    /** @return list<ModulePackage> */
    public function packages(): array
    {
        return $this->packages ??= $this->scan();
    }

    /** @return list<ModulePackage> */
    private function scan(): array
    {
        $packages = [];
        if ($this->installedJsonPath !== null && is_file($this->installedJsonPath)) {
            $installed = self::read($this->installedJsonPath);
            $entries = $installed['packages'] ?? $installed;
            if (! is_array($entries) || ! array_is_list($entries)) {
                throw new UnexpectedValueException('Expected a Composer package list.');
            }
            foreach ($entries as $entry) {
                $package = $this->parse($entry, '0.0.0');
                if ($package instanceof ModulePackage) {
                    $packages[$package->name] = $package;
                }
            }
        }

        // Local definitions supplement Composer during workspace development.
        // Partial editions can leave source files outside the active autoloader.
        if ($this->basePath !== null) {
            foreach (['core', 'packages'] as $directory) {
                $files = glob(rtrim($this->basePath, '/').'/'.$directory.'/*/composer.json');
                if ($files === false) {
                    throw new UnexpectedValueException("Unable to inventory $directory.");
                }
                foreach ($files as $path) {
                    $package = $this->parse(self::read($path), '2.0.0');
                    if ($package instanceof ModulePackage) {
                        $packages[$package->name] ??= $package;
                    }
                }
            }
        }

        // An extension shipped inside another Composer package still has an
        // independent activation lifecycle. Never grant it the host's core status.
        foreach ($this->bundled as $definition) {
            if (! $definition instanceof ModuleDefinition) {
                throw new UnexpectedValueException('Bundled modules must be Packman module definitions.');
            }
            $name = $definition->manifest()->composerName;
            if (isset($packages[$name])) {
                throw new UnexpectedValueException("Duplicate bundled module $name.");
            }
            $packages[$name] = new ModulePackage($name, $definition::class, DiscoverySource::Bundled, '2.0.0');
        }

        usort($packages, static function (ModulePackage $a, ModulePackage $b): int {
            $precedence = $a->source->precedence() <=> $b->source->precedence();

            return $precedence !== 0 ? $precedence : strcmp($a->name, $b->name);
        });

        return $packages;
    }

    /** @return array<mixed> */
    private static function read(string $path): array
    {
        $bytes = file_get_contents($path);
        $data = $bytes === false ? null : json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new UnexpectedValueException("Invalid package metadata at $path.");
        }

        return $data;
    }

    private function parse(mixed $entry, string $fallbackVersion): ?ModulePackage
    {
        if (! is_array($entry)) {
            throw new UnexpectedValueException('Expected Composer package metadata.');
        }

        $class = $entry['extra']['packman']['module'] ?? null;
        if ($class === null) {
            return null;
        }
        $name = $entry['name'] ?? null;
        if (! is_string($class) || $class === '' || ! is_string($name) || $name === '') {
            throw new UnexpectedValueException('Expected a package name and an extra.packman.module class.');
        }
        if (! class_exists($class)) {
            return null;
        }
        if (! is_subclass_of($class, ModuleDefinition::class)) {
            throw new UnexpectedValueException("Invalid module definition $class in $name.");
        }

        return new ModulePackage(
            $name,
            $class,
            $this->source($name, $entry['extra']['flexcms']['layer'] ?? null),
            is_string($entry['version'] ?? null) ? $entry['version'] : $fallbackVersion,
        );
    }

    private function source(string $name, mixed $layer): DiscoverySource
    {
        if (in_array($layer, ['foundation', 'platform'], true)) {
            return DiscoverySource::Core;
        }
        if ($layer === 'cms' || $layer === 'product') {
            return DiscoverySource::Official;
        }
        foreach ($this->options->officialPrefixes as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return DiscoverySource::Official;
            }
        }

        return str_starts_with($name, 'studio/') ? DiscoverySource::Studio : DiscoverySource::Marketplace;
    }
}
