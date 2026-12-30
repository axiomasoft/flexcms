<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Events;

use DateTimeImmutable;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Foundation\Messaging\Data\MessageContract;
use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Foundation\Messaging\Data\MessagePayload;
use FlexCMS\Foundation\Messaging\Enums\MessageClass;
use FlexCMS\Foundation\Messaging\Enums\PiiClass;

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
