<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Declares render block keys and definition classes for compile-time block compilation.
 * Must return only scalars and class-strings (no Closures).
 */
interface WithBlocks
{
    /**
     * @return list<string|array{key: string, definition: class-string, variants?: list<string>}>
     */
    public function blocks(): array;
}
