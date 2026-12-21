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

final readonly class PublicationChanged
{
    public function __construct(
        public string $installationId,
        public string $siteId,
        public string $previousGeneration,
        public string $generation,
        public string $manifestHash,
    ) {}

    public static function contract(string $owner): MessageContract
    {
        return new MessageContract(
            name: 'publication.changed',
            version: 1,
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
            name: 'publication.changed',
            contractVersion: 1,
            occurredAt: $occurredAt,
            scope: $scope,
            payload: new MessagePayload([
                'installationId' => $this->installationId,
                'siteId' => $this->siteId,
                'restoreEpoch' => $scope->restoreEpoch,
                'previousGeneration' => $this->previousGeneration,
                'generation' => $this->generation,
                'manifestHash' => $this->manifestHash,
            ]),
            piiClass: PiiClass::None,
            subject: new RecordRef(entity: 'cms.site', id: $this->siteId),
            correlationId: $correlationId,
        );
    }
}
