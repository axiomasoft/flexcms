<?php

declare(strict_types=1);

namespace Flex\Publication\Events;

use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Enums\MessageClass;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\StoredEvent;
use InvalidArgumentException;

/** The new release is active. Consumers compare the epoch: an event from before a restore describes another history. */
#[StoredEvent(PublicationReleased::CONTRACT_NAME, PublicationReleased::CONTRACT_VERSION)]
final readonly class PublicationReleased
{
    public const string CONTRACT_NAME = 'publication.released';

    public const int CONTRACT_VERSION = 1;

    public function __construct(
        public ?int $previousReleaseNo,
        public int $releaseNo,
        public string $manifestHash,
        public string $restoreEpoch,
    ) {
        if ($releaseNo < 1) {
            throw new InvalidArgumentException('PublicationReleased releaseNo must be >= 1.');
        }
        if ($previousReleaseNo !== null && $previousReleaseNo < 1) {
            throw new InvalidArgumentException('PublicationReleased previousReleaseNo must be null or >= 1.');
        }
        if (trim($manifestHash) === '') {
            throw new InvalidArgumentException('PublicationReleased manifestHash must be non-empty.');
        }
        if (trim($restoreEpoch) === '') {
            throw new InvalidArgumentException('PublicationReleased restoreEpoch must be non-empty.');
        }
    }

    public static function contract(string $owner): MessageContract
    {
        return new MessageContract(
            name: self::CONTRACT_NAME,
            version: self::CONTRACT_VERSION,
            class: MessageClass::IntegrationEvent,
            owner: $owner,
            maxPiiClass: PiiClass::None,
            channel: 'cms.publication',
        );
    }
}
