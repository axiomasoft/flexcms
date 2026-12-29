<?php

declare(strict_types=1);

namespace Chatom\Events\Internal;

use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Contracts\IntegrationEvents;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\EventId;
use Chatom\Events\IntegrationEvent;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Outbox\Internal\DeliveryJson;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use WeakMap;

#[Internal]
final class IntegrationEventRecorder implements IntegrationEvents
{
    /** @var WeakMap<OperationContext, array<string, EventId>> */
    private WeakMap $occurrences;

    public function __construct(
        private readonly TransactionEpochs $epochs,
        private readonly SpaceTransactions $transactions,
        private readonly SpaceDefinitions $spaces,
        private readonly EventFamilyRegistry $families,
        private readonly PluginContributions $plugins,
        private readonly EventEnvelopeFactory $envelopes,
        private readonly OutboxWriter $outbox,
        private readonly EventAuthorization $authorization,
    ) {
        $this->occurrences = new WeakMap;
    }

    public function record(OperationContext $context, IntegrationEvent $event): EventId
    {
        $this->epochs->assertOperation($context, [Phase::Record]);
        $connection = $this->transactions->connection($context->space());

        if (! $context instanceof RunningOperation || $context->recordOwner() === null || ! $context->changed()
            || $connection->getName() !== $context->connection() || $connection->transactionLevel() < 1 || ! $connection->getPdo()->inTransaction()) {
            throw new LogicException('INTEGRATION_EVENT_RECORD_TRANSACTION_REQUIRED');
        }
        $family = $this->families->findFamily($event->familyKey);
        $schema = $this->plugins->graph()->eventSchemas[$event->familyKey] ?? null;

        if (! $family instanceof EventFamily || $family->owner !== $context->recordOwner() || $schema === null || ! $family->recipientPolicy instanceof EventRecipientPolicy) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_OWNER_OR_FAMILY_INVALID');
        }

        if (isset(($this->occurrences[$context] ?? [])[$event->occurrenceKey])) {
            throw new LogicException('INTEGRATION_EVENT_OCCURRENCE_CONFLICT');
        }
        EventSchema::validate($schema, $event->data);

        if ((in_array($family->revisionScope, ['channel', 'message'], true) && $event->resourceRevision === null)
            || (isset($event->data['revision']) && $event->data['revision'] !== $event->resourceRevision)) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_REVISION_INVALID');
        }
        $prefix = PluginGraphCompiler::operationSegment($family->owner).'/';

        if (! str_starts_with($event->subject, $prefix)) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_SUBJECT_NAMESPACE_INVALID');
        }
        DeliveryJson::encode($event->data);

        if (array_intersect(array_keys($event->data), $family->viewerFields) !== []) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_PRIVACY_INVALID');
        }
        // Actor-owned subscriptions survive target removal; topic-scoped read watermarks still require visibility.
        $channel = $family->recipientPolicy === EventRecipientPolicy::Actor
            ? ($event->data['topic_id'] ?? null)
            : basename($event->subject);

        if ($channel !== null && ! is_string($channel)) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_SPACE_OR_VISIBILITY_INVALID');
        }
        $metadata = [
            'family' => $family->family, 'policy' => $family->recipientPolicy->value,
            'actor' => ['type' => $context->actor()->type, 'id' => $context->actor()->id],
            'channel_id' => $channel, 'space' => $context->space()->value,
            'tenant' => $context->tenant(),
        ];

        if ($family->recipientPolicy !== EventRecipientPolicy::Actor && isset($event->data['topic_id']) && $event->data['topic_id'] !== $channel) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_SUBJECT_RESOURCE_MISMATCH');
        }

        if (! $this->authorization->producer($context, $metadata)) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_SPACE_OR_VISIBILITY_INVALID');
        }
        $id = new EventId((string) Str::uuid7());
        $envelope = $this->envelopes->wrap(
            $family, $id->value, $event->data, $context->space()->value,
            $family->audience === EventAudience::Shared ? null : $context->actor(),
            $event->subject, revision: $event->resourceRevision, shared: $family->audience === EventAudience::Shared,
        )->toArray();

        if ($family->audience === EventAudience::Shared && ! $this->authorization->sharedVisible($context->space(), $channel, $envelope, $family)) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_SPACE_OR_VISIBILITY_INVALID');
        }
        // Reserve before fanout: a consumer reentering this context cannot reuse the occurrence.
        $this->occurrences[$context] = [...($this->occurrences[$context] ?? []), $event->occurrenceKey => $id];
        $this->outbox->stage($this->spaces->get($context->space()), $family->wireKey, $id->value,
            ['__integration' => $metadata, 'envelope' => $envelope], $channel);

        return $id;
    }
}
