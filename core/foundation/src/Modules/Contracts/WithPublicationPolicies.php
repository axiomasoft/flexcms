<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Declares readiness and disable-policy classes for publication checks.
 * Must return only class-strings (no Closures).
 */
interface WithPublicationPolicies
{
    /**
     * @return list<class-string>
     */
    public function publicationPolicies(): array;
}
