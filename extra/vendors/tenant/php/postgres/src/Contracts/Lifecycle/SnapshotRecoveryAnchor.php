<?php

declare(strict_types=1);

namespace Tenant\Postgres\Contracts\Lifecycle;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** RecoveryAnchor able to read generation and retained entries atomically in a single snapshot. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SnapshotRecoveryAnchor extends RecoveryAnchor
{
    /** @return array{generation: string, entries: array<string, array<string, mixed>>} */
    public function snapshot(): array;
}
