<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Declares HTTP routes validated by ConflictDetector using Uri\Rfc3986\Uri.
 * Must return only scalars and class-strings (no Closures).
 */
interface WithRoutes
{
    /**
     * @return list<array{method: string, uri: string, action: class-string|array{0: class-string, 1: string}, name?: string, middleware?: list<string>}>
     */
    public function routes(): array;
}
