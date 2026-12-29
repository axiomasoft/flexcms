<?php

declare(strict_types=1);

namespace Chatom\Search\Contracts;

use Chatom\Search\Data\SearchProjectionMutation;
use Chatom\Search\Enums\ProjectionWriteResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Atomically fence retired index generations and compare document revisions at the
 * destination, including deletes. Generation is an index incarnation, not merely
 * a per-document counter: an old generation cannot insert another absent document.
 * Equal versions with unequal content MUST throw ProjectionContentConflict. Retain
 * tombstones at least through the delivery redrive horizon (default 30 days).
 * A PHP read followed by an unconditional write does not satisfy this contract.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SearchProjectionSink
{
    public function apply(SearchProjectionMutation $mutation): ProjectionWriteResult;
}
