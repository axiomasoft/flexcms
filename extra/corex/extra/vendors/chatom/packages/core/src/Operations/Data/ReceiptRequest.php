<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Documents\Internal\ImmutableJson;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The idempotency key of one plugin operation run. The receipt is unique per (space, actor, operation, target key,
 * client key); the intent is hashed (canonical JSON,  version 1) so a retry with another intent conflicts.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ReceiptRequest
{
    /**
     * @param  string  $targetKey  what the operation acts on, e.g. 'category:42'
     * @param  string  $clientKey  the caller's idempotency key (e.g. X-Idempotency-Key)
     * @param  array<mixed>  $intent  JSON scalars and arrays only
     */
    public function __construct(
        public string $targetKey,
        public string $clientKey,
        array $intent,
    ) {
        if ($targetKey === '' || $clientKey === '') {
            throw new InvalidArgumentException('A receipt request needs a non-empty target key and client key.');
        }

        $this->intent = ImmutableJson::copy($intent);
    }

    /** @var array<mixed> */
    public array $intent;
}
