<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Declares code-first blueprint definition classes.
 * Must return only class-strings (no Closures).
 */
interface WithBlueprints
{
    /**
     * @return list<class-string>
     */
    public function blueprints(): array;
}
