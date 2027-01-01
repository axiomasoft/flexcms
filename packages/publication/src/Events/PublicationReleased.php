<?php

declare(strict_types=1);

namespace Flex\Publication\Events;

use DateTimeImmutable;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\MessageClass;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;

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

    public function toEventEnvelope(
        ExecutionContext $scope,
        string $eventId,
        string $correlationId,
        DateTimeImmutable $occurredAt,
    ): EventEnvelope {
        $payload = [
            'installationId' => $this->installationId,
            'siteId' => $this->siteId,
            'restoreEpoch' => $scope->restoreEpoch,
            'previousReleaseNo' => $this->previousReleaseNo,
            'releaseNo' => $this->releaseNo,
            'manifestHash' => $this->manifestHash,
            '_eventVersion' => self::CONTRACT_VERSION,
            '_context' => $scope->toScalarProjection(),
        ];
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));

        return new EventEnvelope(
            eventId: $eventId,
            eventType: self::CONTRACT_NAME,
            schemaVersion: self::CONTRACT_VERSION,
            occurredAt: $occurredAt,
            producerCell: 'flexcms.publication',
            routingScope: 'intra_account',
            accountId: $scope->tenantId,
            scopeId: $scope->scope->scopeId,
            originScopeType: 'site',
            originScopeId: $scope->scope->scopeId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'cms.site:'.$this->siteId,
            orderingSeq: max(1, $this->releaseNo),
            revision: max(0, $this->releaseNo),
            payloadSha256: JcsDigest::ofCanonical($canonical)->value,
            traceparent: null,
            causationId: null,
            correlationId: $correlationId,
            payload: $payload,
        );
    }
}
