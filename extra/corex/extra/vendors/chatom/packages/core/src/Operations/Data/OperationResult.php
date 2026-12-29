<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Operations\Enums\ReceiptCode;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The result of Operations::run(): created (committed a change), unchanged (idempotent no-op) or replayed (an
 * earlier run with the same client key), plus the facts the stages put on the blackboard.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OperationResult
{
    /** @param  array<class-string, object>  $facts */
    public function __construct(
        public string $operation,
        public string $operationId,
        public ReceiptCode $outcome,
        private array $facts = [],
    ) {}

    public function changed(): bool
    {
        return $this->outcome === ReceiptCode::Created;
    }

    public function replayed(): bool
    {
        return $this->outcome === ReceiptCode::Replayed;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $fact
     * @return T|null
     */
    public function fact(string $fact): ?object
    {
        $value = $this->facts[$fact] ?? null;

        /** @var T|null $value */
        return $value;
    }
}
