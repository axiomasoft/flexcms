<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

/**
 * Outcome of TX2 CAS finalization in RemoteCustodyEffectStore.
 */
final readonly class CustodyFinalizeResult
{
    public function __construct(
        public bool $applied,
        public bool $alreadyFinalized,
        public ?string $currentStatus,
        public bool $remoteReplayed,
    ) {}

    public function isSucceeded(): bool
    {
        return $this->applied || $this->alreadyFinalized;
    }
}
