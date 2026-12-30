<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Declares static class lists for compile-time discovery without runtime filesystem scans.
 * Must return only scalars and class-strings (no Closures).
 */
interface WithCompileTimeDiscovery
{
    /**
     * @return array<string, list<class-string>>
     */
    public function discoverableClasses(): array;
}
