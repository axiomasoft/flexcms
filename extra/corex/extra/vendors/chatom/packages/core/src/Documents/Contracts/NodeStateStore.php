<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReconciliation;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Documents\Data\NodeStateWrite;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface NodeStateStore
{
    public function persist(NodeStateWrite $write): void;

    public function reconcile(NodeStateReconciliation $reconciliation): void;

    public function exists(NodeStateKey $key): bool;

    /** @return list<NodeStateSnapshot> */
    public function readMany(NodeStateReadBatch $batch): array;
}
