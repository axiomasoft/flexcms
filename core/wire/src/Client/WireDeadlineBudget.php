<?php

declare(strict_types=1);

namespace Flex\Wire\Client;

use Closure;
use Flex\Wire\WireError;
use InvalidArgumentException;

final readonly class WireDeadlineBudget
{
    public const int RESERVE_MS = 150;

    public const int HOP_OVERHEAD_MS = 50;

    public const int RECEIVER_MIN_MS = self::RESERVE_MS + 1;

    public const int CALLER_MIN_MS = self::RECEIVER_MIN_MS + self::HOP_OVERHEAD_MS;

    public const int MAX_MS = 300_000;

    public const int CONNECT_TIMEOUT_MS = 500;

    /** @param Closure(): int $nowNs */
    private function __construct(private int $expiresAtNs, private Closure $nowNs) {}

    /** @param (Closure(): int)|null $nowNs */
    public static function start(int $milliseconds, ?Closure $nowNs = null, ?int $startedAtNs = null): self
    {
        if ($milliseconds < 0 || $milliseconds > self::MAX_MS) {
            throw new InvalidArgumentException('Wire budget is outside the supported range.');
        }
        $nowNs ??= static fn (): int => (int) hrtime(true);

        return new self(($startedAtNs ?? $nowNs()) + $milliseconds * 1_000_000, $nowNs);
    }

    /** @param (Closure(): int)|null $nowNs */
    public static function fromDeadlineNs(int $expiresAtNs, ?Closure $nowNs = null): self
    {
        if ($expiresAtNs <= 0) {
            throw new InvalidArgumentException('Wire deadline must be a positive monotonic reading in nanoseconds.');
        }

        return new self($expiresAtNs, $nowNs ?? static fn (): int => (int) hrtime(true));
    }

    public static function admitInbound(int $remainingMs): void
    {
        if ($remainingMs < self::RECEIVER_MIN_MS) {
            throw self::exceeded();
        }
    }

    public function remainingMs(): int
    {
        return max(0, intdiv($this->expiresAtNs - ($this->nowNs)(), 1_000_000));
    }

    public function outboundMs(WireDeadlineClass $class): int
    {
        $remaining = $this->remainingMs();
        if ($remaining < self::CALLER_MIN_MS) {
            throw self::exceeded();
        }

        return min($class->value, $remaining - self::HOP_OVERHEAD_MS);
    }

    public function statementTimeoutMs(): int
    {
        $remaining = $this->remainingMs();
        if ($remaining === 0) {
            throw self::exceeded();
        }

        return max(1, $remaining - self::RESERVE_MS);
    }

    public static function exceeded(): WireError
    {
        return new WireError('deadline_exceeded', 504, 'Insufficient Wire deadline budget.', true);
    }
}
