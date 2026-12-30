<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Contracts;

/**
 * Post-commit wake-up hint contract for signaling dirty tenant databases to outbox workers.
 */
interface DirtySetSignalInterface
{
    /**
     * Emits a non-blocking wake-up hint bounded by $budgetMs.
     * Must return false rather than throwing when the signaling accelerator is momentarily unreachable.
     */
    public function signal(string $accountId, int $occurredAtMs, int $budgetMs = 50): bool;
}
