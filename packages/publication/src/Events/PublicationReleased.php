<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Events;

use CoreX\Data\Data\DataScope;
use CoreX\Data\Data\RecordRef;
use CoreX\Messaging\Data\MessageContract;
use CoreX\Messaging\Data\MessageEnvelope;
use CoreX\Messaging\Data\MessagePayload;
use CoreX\Messaging\Enums\MessageClass;
use CoreX\Messaging\Enums\PiiClass;
use DateTimeImmutable;

final readonly class PublicationReleased
{
    public const string CONTRACT_NAME = 'publication.released';

    public const int CONTRACT_VERSION = 1;

    public function __construct(
        public string $installationId,
        public string $siteId,
        public ?int $previousReleaseNo,
        public int $releaseNo,
        public string $manifestHash,
    ) {}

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

    public function envelope(
        DataScope $scope,
        string $messageId,
        string $correlationId,
        DateTimeImmutable $occurredAt,
    ): MessageEnvelope {
        return new MessageEnvelope(
            messageId: $messageId,
            source: 'urn:flex:publication',
            name: self::CONTRACT_NAME,
            contractVersion: self::CONTRACT_VERSION,
            occurredAt: $occurredAt,
            scope: $scope,
            payload: new MessagePayload([
                'installationId' => $this->installationId,
                'siteId' => $this->siteId,
                'restoreEpoch' => $scope->restoreEpoch,
                'previousReleaseNo' => $this->previousReleaseNo,
                'releaseNo' => $this->releaseNo,
                'manifestHash' => $this->manifestHash,
            ]),
            piiClass: PiiClass::None,
            subject: new RecordRef(entity: 'cms.site', id: $this->siteId),
            correlationId: $correlationId,
        );
    }
}
