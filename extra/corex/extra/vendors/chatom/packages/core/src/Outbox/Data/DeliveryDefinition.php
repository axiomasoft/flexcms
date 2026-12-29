<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Chatom\Outbox\Contracts\DeliveryHandler;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Declarative payload support and operational policy; never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DeliveryDefinition
{
    /**
     * @param  class-string<DeliveryHandler>  $handler
     * @param  non-empty-list<int>  $supportedVersions
     */
    public function __construct(
        public string $key,
        public string $handler,
        public int $version,
        public array $supportedVersions,
        public int $maxAttempts = 12,
        public int $leaseSeconds = 120,
        public int $timeoutSeconds = 60,
    ) {
        if (strlen($key) > 128 || preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/D', $key) !== 1) {
            throw new InvalidArgumentException('DELIVERY_KEY_INVALID');
        }

        $this->validateVersions($supportedVersions, $version);

        if ($version < 1 || $maxAttempts < 1 || $timeoutSeconds < 1 || $leaseSeconds - $timeoutSeconds < 10) {
            throw new InvalidArgumentException('DELIVERY_POLICY_INVALID');
        }
    }

    /** Also validate native PHP calls and decoded configuration before trusting their declared list shape. */
    private function validateVersions(mixed $versions, int $producer): void
    {
        if (! is_array($versions) || ! array_is_list($versions) || $versions === []
            || count(array_unique($versions, SORT_REGULAR)) !== count($versions)
            || ! in_array($producer, $versions, true)) {
            throw new InvalidArgumentException('DELIVERY_SUPPORTED_VERSIONS_INVALID');
        }
        foreach ($versions as $supported) {
            if (! is_int($supported) || $supported < 1) {
                throw new InvalidArgumentException('DELIVERY_SUPPORTED_VERSIONS_INVALID');
            }
        }

    }
}
