<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Audit\AuditIntents;
use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Internal\Services\RecordingAuditRecorder;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use LogicException;
use Packman\Attributes\Internal;

/** Required first-party audit. Success promises local intent; a remote destination row is eventual. */
#[Internal]
final readonly class CoreAuditIntents implements AuditIntents
{
    public function __construct(
        private AuditSettings $settings,
        private SpaceTransactions $transactions,
        private DeliveryWriter $deliveries,
        private PluginContributions $plugins,
        private TenantContext $tenants,
        private IdempotentAuditSink $sink,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->enabled;
    }

    public function record(AuditIntent $intent): AuditId
    {
        if (! $this->enabled()) {
            return $intent->id;
        }
        $definition = $this->plugins->graph()->auditSinks[$this->settings->destination]
            ?? throw new LogicException('IDEMPOTENT_AUDIT_SINK_REQUIRED');
        $record = AuditContent::capture($intent);
        $hash = AuditContent::hash($record);
        $this->deliveries->stage($intent->space, DeliverySource::audit($intent->id->value), 'core.audit', $definition->destinationId, [
            'version' => $definition->schemaVersion, 'destination_revision' => (string) $definition->schemaVersion,
            'audience_policy' => 'audit.system', 'record' => $record->toArray(), 'content_hash' => $hash,
            'event_id' => $intent->eventId?->value, 'tenant' => $this->tenants->current()?->value,
        ]);

        // Only the known local database adapter may share the caller's commit. Arbitrary host sinks are remote.
        // The optional test adapter observes local intents; it never replaces their durable ledger truth.
        if ($definition->destinationId === 'core.database') {
            if (($this->sink instanceof DatabaseAuditRecorder && $this->sink->usesConnection($this->transactions->connection($intent->space)))
                || $this->sink instanceof RecordingAuditRecorder) {
                $this->sink->append($record, $hash);
            }
        }

        return $intent->id;
    }
}
