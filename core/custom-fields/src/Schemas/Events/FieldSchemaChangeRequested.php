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
final readonly class FieldSchemaChangeRequested
{
    public const string NAME = 'fields.schema.requested';

    public function __construct(public DataScope $scope, public EntityHandle $subject, public string $plan, public string $digest) {}

    public function envelope(string $messageId, DateTimeImmutable $occurredAt, string $correlationId, string $causationId): MessageEnvelope
    {
        return new MessageEnvelope(messageId: $messageId, source: 'urn:corex:custom-fields', name: self::NAME, contractVersion: 2, occurredAt: $occurredAt,
            scope: $this->scope, subject: $this->subject, payload: new MessagePayload(['plan_ref' => $this->plan, 'plan_digest' => $this->digest]),
            piiClass: PiiClass::Pseudonymous, correlationId: $correlationId, causationId: $causationId);
    }
}
