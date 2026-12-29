<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Exceptions\AuditContentConflict;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/** No continuing-moderator check: the configured system sink owns historical audit access. */
#[Internal]
final readonly class AuditDelivery implements DeliveryHandler
{
    public function __construct(private AuditSettings $settings, private PluginContributions $plugins, private TenantContext $tenants) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        $definition = $this->plugins->graph()->auditSinks[$delivery->destinationKey] ?? null;

        if (! $this->settings->enabled || $definition === null || $this->settings->destination !== $delivery->destinationKey
            || (string) $definition->schemaVersion !== ($delivery->payload['destination_revision'] ?? null)) {
            return DeliveryResult::permanentFailure('AUDIT_DESTINATION_UNAVAILABLE');
        }

        if (($delivery->payload['tenant'] ?? null) !== $this->tenants->current()?->value) {
            return DeliveryResult::permanentFailure('AUDIT_TENANT_MISMATCH');
        }
        $sink = $delivery->destinationKey === 'core.database' ? resolve(IdempotentAuditSink::class) : resolve($definition->handler);

        if (! $sink instanceof IdempotentAuditSink) {
            return DeliveryResult::permanentFailure('IDEMPOTENT_AUDIT_SINK_REQUIRED');
        }
        $record = AuditContent::decode(Values::record($delivery->payload['record'] ?? null));
        $hash = Values::string($delivery->payload['content_hash'] ?? null);

        if ($record->id !== $delivery->source->sourceId || ! hash_equals(AuditContent::hash($record), $hash)) {
            return DeliveryResult::permanentFailure('AUDIT_CONTENT_CONFLICT');
        }

        try {
            $sink->append($record, $hash);
        } catch (AuditContentConflict) {
            return DeliveryResult::permanentFailure('AUDIT_CONTENT_CONFLICT');
        }

        return DeliveryResult::succeeded();
    }
}
