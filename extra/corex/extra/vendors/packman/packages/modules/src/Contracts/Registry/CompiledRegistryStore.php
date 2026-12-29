<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Registry;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Compiler\CompiledRegistry;

/**
 * Persistence boundary for the compiled module registry artifact read on the hot path
 * and written by `modules:compile`.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface CompiledRegistryStore
{
    /**
     * Reads and validates the persisted compiled registry payload, or returns null when absent.
     *
     * @return array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>}|null
     */
    public function read(): ?array;

    /**
     * Persists the compiled module metadata and registry slices atomically.
     *
     * @param  list<CompiledModule>  $modules
     */
    public function write(array $modules, CompiledRegistry $registry): void;

    /** Whether a persisted compiled registry artifact is currently available to read. */
    public function isAvailable(): bool;
}
