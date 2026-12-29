<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Stages;

use Chatom\Agents\Internal\Pipeline\CaptureAgentInvocations;
use Chatom\Audit\Internal\RecordOperationAudit;
use Chatom\Broadcasting\Internal\Services\RealtimePublisher;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Packman\Attributes\Internal;

/**
 * core.record-outbox (Record, Db): writes every collected intent into the space outbox in the operation's
 * transaction. Outbox consumers run when the intent is staged, as before.
 */
#[Internal]
final readonly class RecordOutboxIntents implements Stage
{
    public function __construct(private SpaceDefinitions $spaces, private RecordOperationAudit $audit, private CaptureAgentInvocations $agents) {}

    public function handle(OperationContext $context): void
    {
        $this->audit->record($context);

        if ($context->has(PendingProjections::class)) {
            $context->get(PendingProjections::class)->publish($context);
        }

        if (! $context->has(OutboxIntents::class)) {
            return;
        }

        $space = $this->spaces->get($context->space());
        $broadcasts = isset(resolve(PluginContributions::class)->graph()->deliveries['core.broadcast'])
            ? resolve(RealtimePublisher::class) : null;

        foreach ($context->get(OutboxIntents::class)->all() as $intent) {
            $snapshots = $broadcasts?->capture($context, $intent) ?? [];
            OutboundIntent::stage(
                space: $space,
                event: $intent['event'],
                eventId: $intent['eventId'],
                payload: [...$intent['payload'], '__actor' => get_object_vars($context->actor()), '__time' => now()->toISOString(),
                    ...($snapshots === [] ? [] : ['__broadcast' => $snapshots])],
                topic: $intent['topic'],
                resourceRevision: $intent['resourceRevision'],
                channelPosition: $intent['channelPosition'],
            );
        }
        $this->agents->record($context);
    }
}
