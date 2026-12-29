<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Contracts\Internal;

use Packman\Attributes\Internal;

/**
 * Resolves a hostname to every address the egress check must judge.
 * Delivery tests bind a fake so no socket or live resolver is used.
 */
#[Internal]
interface DnsResolver
{
    /**
     * @return list<string>
     */
    public function resolve(string $host): array;
}
