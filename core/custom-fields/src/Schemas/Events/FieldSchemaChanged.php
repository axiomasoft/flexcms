<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Events;

use DateTimeImmutable;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Foundation\Messaging\Data\MessagePayload;
use FlexCMS\Foundation\Messaging\Enums\PiiClass;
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
