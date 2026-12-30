<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Declares outbox event contracts and listener class-strings.
 * Must return only scalars and class-strings (no Closures).
 */
interface WithEvents
{
    /**
     * @return array{publishes?: list<string>, listens?: array<string, list<class-string>>}
     */
    public function events(): array;
}
