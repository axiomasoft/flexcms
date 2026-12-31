<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Events;

use DateTimeImmutable;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FieldSchemaChanged
{
    public const string NAME = 'fields.schema.changed';

    public function __construct(public DataScope $scope, public EntityHandle $subject, public string $base, public string $target, public string $mappingDigest) {}

    public function envelope(string $messageId, DateTimeImmutable $occurredAt, string $correlationId, string $causationId): MessageEnvelope
    {
        return new MessageEnvelope(messageId: $messageId, source: 'urn:corex:custom-fields', name: self::NAME, contractVersion: 2, occurredAt: $occurredAt,
            scope: $this->scope, subject: $this->subject, payload: new MessagePayload(['base' => $this->base, 'target' => $this->target, 'mapping_digest' => $this->mappingDigest]),
            piiClass: PiiClass::Pseudonymous, correlationId: $correlationId, causationId: $causationId);
    }
}
