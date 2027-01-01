<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules;

use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Enums\DiscoverySource;

/**
 * Single source of truth for whether a module belongs to the always-active
 * shipped composition (`core` / `official`) or is a toggleable extension.
 */
final class ModuleCompositionPolicy
{
    /** @var array<string, DiscoverySource>|null */
    private ?array $sources = null;

    public function __construct(
        private readonly CompiledRegistryStore $compiledStore,
        private readonly ModuleDiscoverer $discoverer,
    ) {}

    public function isAlwaysActive(string $module): bool
    {
        $source = $this->loadSources()[$module] ?? null;

        return $source === DiscoverySource::Core || $source === DiscoverySource::Official;
    }

    /** @return list<string> */
    public function compositionModuleNames(): array
    {
        $names = [];
        foreach ($this->loadSources() as $name => $source) {
            if ($source === DiscoverySource::Core || $source === DiscoverySource::Official) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    /** @return array<string, DiscoverySource> */
    private function loadSources(): array
    {
        if ($this->sources !== null) {
            return $this->sources;
        }

        $descriptors = $this->compiledStore->exists()
            ? $this->compiledStore->load()->modules
            : $this->discoverer->discover();

        $map = [
            'flexcms/foundation' => DiscoverySource::Core,
        ];
        foreach ($descriptors as $descriptor) {
            $map[$descriptor->name] = $descriptor->source;
        }

        $this->sources = $map;

        return $this->sources;
    }
}
