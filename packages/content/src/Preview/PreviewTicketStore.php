<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * In-memory / session-scoped server store for short-lived preview tickets and opaque marker maps.
 * Never persists secrets or marker maps to public logs or external files.
 */
final class PreviewTicketStore
{
    /** @var array<string, array<string, mixed>> */
    private array $tickets = [];

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /** @param ?Closure(): DateTimeImmutable $clock */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    /** @param Closure(): DateTimeImmutable $clock */
    public function setClock(Closure $clock): void
    {
        $this->clock = $clock;
    }

    /** @param array<string, mixed> $record */
    public function put(string $token, array $record): void
    {
        $this->tickets[$token] = $record;
    }

    /** @return ?array<string, mixed> */
    public function get(string $token): ?array
    {
        return $this->tickets[$token] ?? null;
    }

    public function markConsumed(string $token): void
    {
        if (isset($this->tickets[$token])) {
            $this->tickets[$token]['consumed'] = true;
        }
    }

    public function revoke(string $token): void
    {
        unset($this->tickets[$token]);
    }

    public function purgeAll(): void
    {
        $this->tickets = [];
    }
}
