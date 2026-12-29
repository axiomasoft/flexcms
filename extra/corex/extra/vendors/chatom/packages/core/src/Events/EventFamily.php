<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Enums\EventRecipientPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * One event family, one wire key, one schema. Schema version is not an entity revision. Privacy belongs to the
 * schema: $viewerFields are the data keys that are private to a recipient and never leave a shared envelope.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class EventFamily
{
    /** @param list<string> $viewerFields data keys that are recipient-private; never leave a shared envelope */
    public function __construct(
        public string $family,
        public string $wireKey,
        public EventKind $kind,
        public EventAudience $audience,
        public string $schema,
        public string $revisionScope,
        public string $recovery,
        public int $schemaVersion = 1,
        public string $owner = 'core',
        public array $viewerFields = [],
        public ?string $wireType = null,
        public ?EventRecipientPolicy $recipientPolicy = null,
        public bool $metadataTombstone = false,
    ) {}

    /** Whether the same bytes reach every recipient — realtime channel, outbound endpoint: audience Shared and not ephemeral. */
    public function shared(): bool
    {
        return $this->audience === EventAudience::Shared && $this->kind !== EventKind::Ephemeral;
    }

    public function type(): string
    {
        return $this->wireType ?? 'chatom.'.$this->wireKey.($this->schemaVersion >= 2 ? '.v'.$this->schemaVersion : '');
    }

    public function dataschema(): string
    {
        return 'urn:chatom:event:'.$this->type().':'.$this->schemaVersion;
    }

    /** @return array<string, bool|int|string|list<string>> */
    public function toArray(): array
    {
        return [
            'family' => $this->family,
            'wire_key' => $this->wireKey,
            'kind' => $this->kind->value,
            'audience' => $this->audience->value,
            'schema' => $this->schema,
            'schema_version' => $this->schemaVersion,
            'owner' => $this->owner,
            'viewer_fields' => $this->viewerFields,
            'type' => $this->type(),
            'dataschema' => $this->dataschema(),
            'revision_scope' => $this->revisionScope,
            'recovery' => $this->recovery,
            ...($this->recipientPolicy instanceof EventRecipientPolicy ? ['recipient_policy' => $this->recipientPolicy->value] : []),
            ...($this->metadataTombstone ? ['metadata_tombstone' => true] : []),
        ];
    }
}
