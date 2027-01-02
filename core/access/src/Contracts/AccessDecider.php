<?php

declare(strict_types=1);

namespace Flex\Access\Contracts;

use Flex\Access\Data\AccessDecision;
use Flex\Foundation\Context\Contracts\Principal;
use NoDiscard;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Three-way authorization port preserving Allow / Deny / NotFound distinctions
 * so callers can return 404 vs 403 accurately without importing Access internals.
 */
#[Spi(kind: SpiKind::Implement, since: '2.0')]
interface AccessDecider
{
    #[NoDiscard]
    public function decide(Principal $p, string $entityKey, string $action, ?object $record = null): AccessDecision;

    /**
     * Decides about several records against one state of the grants. The number of queries does not
     * depend on the number of records.
     *
     * @param  list<object>  $records
     * @return list<AccessDecision> In the order of the records.
     */
    #[NoDiscard]
    public function decideMany(Principal $p, string $entityKey, string $action, array $records): array;
}
