<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Chatom\Outbox\Enums\DeliveryOutcome;
use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DeliveryResult
{
    private function __construct(
        public DeliveryOutcome $outcome,
        public ?DateTimeImmutable $availableAt = null,
        public ?string $errorCode = null,
        public ?string $reason = null,
    ) {}

    public static function succeeded(): self
    {
        return new self(DeliveryOutcome::Succeeded);
    }

    public static function retry(DateTimeImmutable $availableAt, string $errorCode): self
    {
        self::code($errorCode);

        return new self(DeliveryOutcome::Retry, $availableAt, $errorCode);
    }

    public static function permanentFailure(string $errorCode): self
    {
        self::code($errorCode);

        return new self(DeliveryOutcome::PermanentFailure, errorCode: $errorCode);
    }

    public static function cancelled(string $reason): self
    {
        self::code($reason);

        return new self(DeliveryOutcome::Cancelled, reason: $reason);
    }

    /**
     * Internal core.push.fanout only: a strictly advancing checkpoint MUST already have
     * committed under the current lease token. Settlement must reject missing advancement
     * with DELIVERY_CONTINUATION_WITHOUT_PROGRESS. This does not reset ordinary retry budgets.
     * The fanout page handler owns cursor ordering and the page transaction.
     */
    public static function continued(DateTimeImmutable $availableAt): self
    {
        return new self(DeliveryOutcome::Continued, $availableAt);
    }

    private static function code(string $code): void
    {
        if (preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $code) !== 1) {
            throw new InvalidArgumentException('DELIVERY_DIAGNOSTIC_INVALID');
        }
    }
}
