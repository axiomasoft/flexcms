<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Events\EventFamily;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use LogicException;
use Packman\Attributes\Internal;

/** Webhook adapter consumes public owner ports; private recorder metadata never reaches the endpoint. */
#[Internal]
final readonly class SharedIntegrationPayload
{
    public function __construct(private ChannelSnapshotReader $channels, private MessageStreamAggregates $messages,
        private TenantContext $tenants, private PayloadAudience $audience) {}

    /** @param array<string, mixed> $payload
     * @param  list<string>|null  $allowlist
     * @return array<string, mixed>
     */
    public function project(EventFamily $family, SpaceId $space, array $payload, ?array $allowlist): array
    {
        $metadata = $this->object($payload['__integration'] ?? null);
        $envelope = $this->object($payload['envelope'] ?? null);

        if (! $family->shared()
            || ($metadata['space'] ?? null) !== $space->value || ($metadata['tenant'] ?? null) !== $this->tenants->current()?->value
            || ($envelope['chatomspace'] ?? null) !== $space->value
            || ($envelope['type'] ?? null) !== $family->type() || ($envelope['dataschema'] ?? null) !== $family->dataschema()) {
            throw new LogicException('INTEGRATION_EVENT_SCOPE_OR_POLICY_CHANGED');
        }
        $channel = $metadata['channel_id'] ?? null;
        $data = $this->object($envelope['data'] ?? null);

        if (! is_string($channel) || ! $this->channels->find($space, ChannelId::from($channel)) instanceof ChannelSnapshot) {
            throw new LogicException('INTEGRATION_EVENT_VISIBILITY_NARROWED');
        }
        $references = [];

        if (! $family->metadataTombstone) {
            foreach (['message_id', 'first_message_id', 'accepted_message_id', 'previous_accepted_message_id'] as $field) {
                $id = $data[$field] ?? null;

                if ($id === null) {
                    continue;
                }

                if (! is_string($id)) {
                    throw new LogicException('INTEGRATION_EVENT_PAYLOAD_INVALID');
                }
                $references[$id] = new MessageReferenceId(ChannelId::from($channel), MessageId::from($id));
            }
        }

        if ($references !== [] && count($this->messages->visibleIds($space, array_values($references))) !== count($references)) {
            throw new LogicException('INTEGRATION_EVENT_VISIBILITY_NARROWED');
        }
        $projected = $this->audience->project($family, $data, $allowlist);
        $envelope['data'] = $projected === [] ? (object) [] : $projected;

        return $envelope;
    }

    /** @return array<string, mixed> */
    private function object(mixed $value): array
    {
        if (! is_array($value)) {
            throw new LogicException('INTEGRATION_EVENT_PAYLOAD_INVALID');
        }
        $object = [];
        foreach ($value as $key => $entry) {
            if (! is_string($key)) {
                throw new LogicException('INTEGRATION_EVENT_PAYLOAD_INVALID');
            }
            $object[$key] = $entry;
        }

        return $object;
    }
}
