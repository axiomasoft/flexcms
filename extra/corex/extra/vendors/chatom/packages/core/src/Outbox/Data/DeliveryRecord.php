<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DeliveryRecord
{
    /** @var array<string, mixed> */
    public array $payload;

    /** @var array<string, mixed> */
    public array $scope;

    /** @var array<string, mixed>|null */
    public ?array $progress;

    public string $idempotencyKey;

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>|null  $progress  Internal core.push.fanout checkpoint only.
     */
    public function __construct(
        public DeliveryId $deliveryId,
        public DeliverySource $source,
        public ?string $sourceEventId,
        public SpaceId $space,
        public string $key,
        public string $destinationKey,
        public int $version,
        public int $attempt,
        array $payload,
        array $scope,
        ?array $progress = null,
    ) {
        $this->payload = ImmutableJson::object($payload);
        $this->scope = ImmutableJson::object($scope);
        $this->progress = $progress === null ? null : ImmutableJson::object($progress);
        $this->idempotencyKey = 'chatom.delivery:'.$deliveryId->value;
    }
}
