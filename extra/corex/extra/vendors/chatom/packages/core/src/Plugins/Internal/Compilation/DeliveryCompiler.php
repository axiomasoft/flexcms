<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Agents\Internal\Services\AgentDelivery;
use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Data\AuditSinkDefinition;
use Chatom\Audit\Internal\AuditDelivery;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Broadcasting\Internal\Services\BroadcastDelivery;
use Chatom\Events\Contracts\IntegrationEventHandler;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\EventSubscription;
use Chatom\Events\Internal\EventSchema;
use Chatom\Events\Internal\IntegrationSubscriptionDelivery;
use Chatom\Notifications\Internal\PushDelivery;
use Chatom\Notifications\Internal\PushFanout;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Search\Contracts\SearchProjectionSink;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Search\Internal\SearchPlugin;
use Chatom\Search\Internal\SearchProjectionDelivery;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use ReflectionClass;
use Throwable;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar */
#[Internal]
final readonly class DeliveryCompiler
{
    /** Reserved now; owning core effect modules add their actual definitions when implemented. */
    public const array CORE_KEYS = ['core.broadcast', 'core.agent', 'core.audit', 'core.search', 'core.push', 'core.push.fanout'];

    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @return array{outboxConsumers: list<class-string>, eventFamilies: list<EventFamily>, telemetryLabels: array<string, list<string>>, deliveries: array<string, DeliveryDefinition>, deliveryOwners: array<string, string>, eventSchemas: array<string, string>, eventSubscriptions: array<string, EventSubscription>, searchProjections: array<string, SearchProjectionDefinition>, auditSinks: array<string, AuditSinkDefinition>}
     */
    public function compile(array $enabled): array
    {
        $deliveries = $deliveryOwners = $eventSchemas = $subscriptions = [];
        $searchProjections = [];
        $auditSinks = ['core.database' => new AuditSinkDefinition('core.database', DatabaseAuditRecorder::class, 1)];
        $deliveries['core.audit'] = new DeliveryDefinition('core.audit', AuditDelivery::class, 1, [1]);
        $deliveryOwners['core.audit'] = 'core';
        $deliveries['core.push'] = new DeliveryDefinition('core.push', PushDelivery::class, 1, [1]);
        $deliveries['core.push.fanout'] = new DeliveryDefinition('core.push.fanout', PushFanout::class, 1, [1]);
        $deliveryOwners['core.push'] = $deliveryOwners['core.push.fanout'] = 'core';
        $agentVersions = $agentSupported = [];
        $this->checks->reserve('audit sink', 'core.database');
        foreach ($enabled as $node) {
            foreach ($node['declarations']['agents'] ?? [] as $agent) {
                $agentVersions[] = $agent->version;
                array_push($agentSupported, ...$agent->supportedVersions);
            }
        }

        if ($agentVersions !== []) {
            $supported = array_values(array_unique(array_filter([...$agentSupported, ...$agentVersions], $this->positiveVersion(...))));
            $deliveries['core.agent'] = new DeliveryDefinition('core.agent', AgentDelivery::class, max(1, ...$agentVersions), $supported === [] ? [1] : $supported);
            $deliveryOwners['core.agent'] = 'core';
        }
        foreach (self::CORE_KEYS as $key) {
            $this->checks->reserve('delivery', $key);
        }

        if (isset($enabled[BroadcastingPlugin::ID])) {
            $deliveries['core.broadcast'] = new DeliveryDefinition('core.broadcast',
                BroadcastDelivery::class, 1, [1]);
            $deliveryOwners['core.broadcast'] = BroadcastingPlugin::ID;
        }

        if (isset($enabled[SearchPlugin::ID])) {
            $deliveries['core.search'] = new DeliveryDefinition('core.search', SearchProjectionDelivery::class, 1, [1]);
            $deliveryOwners['core.search'] = SearchPlugin::ID;
        }
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['auditSinks'] ?? [] as $definition) {
                $this->checks->checkClass($id, $node, 'auditSinks', $definition->handler, IdempotentAuditSink::class);

                if ($this->checks->claim('audit sink', $definition->destinationId, $id, $node['class'].'::auditSink '.$definition->handler)) {
                    $auditSinks[$definition->destinationId] = $definition;
                }
            }

            foreach ($declarations['searchProjections'] ?? [] as $definition) {
                $this->checks->checkClass($id, $node, 'searchProjections', $definition->handler, SearchProjectionSink::class);

                if ($this->checks->claim('search projection', $definition->destinationId, $id, $node['class'].'::searchProjection '.$definition->handler)) {
                    $searchProjections[$definition->destinationId] = $definition;
                }
            }

            foreach ($declarations['deliveries'] ?? [] as $definition) {
                if (! str_starts_with($definition->key, $id.'.')) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} delivery key must use its owner prefix";
                }

                if ($definition->handler !== IntegrationSubscriptionDelivery::class
                    || ! array_any($declarations['eventSubscriptions'] ?? [], static fn (EventSubscription $s): bool => $s->key === $definition->key)) {
                    $this->checks->checkClass($id, $node, 'deliveries', $definition->handler, DeliveryHandler::class);
                }

                if (class_exists($definition->handler) && ! new ReflectionClass($definition->handler)->isInstantiable()) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} delivery handler must be concrete";
                }

                if ($this->checks->claim('delivery', $definition->key, $id, $node['class'].'::delivery '.$definition->handler)) {
                    $deliveries[$definition->key] = $definition;
                    $deliveryOwners[$definition->key] = $id;
                }
            }

            foreach ($declarations['outboxConsumers'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'outboxConsumers', $class, OutboxConsumer::class);
            }

            foreach ($declarations['eventFamilies'] ?? [] as $family) {
                if ($family->owner !== $id || preg_match('/^'.preg_quote($id, '/').'\.[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/', $family->wireKey) !== 1 || $family->schema !== $family->wireKey || $family->schemaVersion < 1) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily must use its owner, prefix and wire-key schema filename";

                    continue;
                }
                $resourceRoot = $node['manifest']->resourceRoot;
                $file = $resourceRoot === null ? null : $resourceRoot.'/contracts/events/'.$family->schema.'.json';

                if ($file === null || ! is_file($file)) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily schema is missing from the resource root of the plugin";
                } elseif ($family->wireType !== null) {
                    try {
                        if (! str_starts_with($family->wireType, $id.'.') || $family->family !== $family->wireKey
                            || $family->wireType !== $family->wireKey || $family->kind !== EventKind::DomainFact
                            || $family->recipientPolicy === null
                            || ($family->audience === EventAudience::Shared) !== ($family->recipientPolicy === EventRecipientPolicy::Channel)
                            || ! in_array($family->audience, [EventAudience::Shared, EventAudience::Process], true)
                            || ($family->schemaVersion === 1 && preg_match('/\.v[0-9]+$/D', $family->wireType) === 1)
                            || ($family->schemaVersion > 1 && ! str_ends_with($family->wireType, '.v'.$family->schemaVersion))) {
                            throw new InvalidArgumentException('explicit type, version or audience policy mismatch');
                        }
                        $schema = file_get_contents($file);

                        if ($schema === false) {
                            throw new InvalidArgumentException('event schema is unreadable');
                        }
                        EventSchema::compile($schema, $family);
                        $eventSchemas[$family->family] = $schema;
                    } catch (Throwable) {
                        $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily explicit type/schema/audience invalid";
                    }
                }
            }
        }

        $outboxConsumers = [];
        $eventFamilies = [];
        $telemetry = [];

        foreach (EventFamilyRegistry::withDefaults()->all() as $family) {
            $this->checks->reserve('event family', $family->family);
            $this->checks->reserve('event wire key', $family->wireKey);
            $this->checks->reserve('event rendered type', $family->type());
        }

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['outboxConsumers'] ?? [] as $value) {
                if (in_array($value, $outboxConsumers, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $outboxConsumers[] = $value;
                }
            }

            foreach ($declarations['eventFamilies'] ?? [] as $family) {
                if ($this->checks->claim('event family', $family->family, $id)) {
                    if (! $this->checks->claim('event wire key', $family->wireKey, $id)) {
                        $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION event wire key {$family->wireKey} ({$id})";
                    }

                    if (! $this->checks->claim('event rendered type', $family->type(), $id)) {
                        $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION event rendered type {$family->type()} ({$id})";
                    }
                    $eventFamilies[] = $family;
                } else {
                    $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION event family {$family->family} ({$id})";
                }
            }

            foreach ($declarations['telemetryLabels'] ?? [] as [$label, $values]) {
                foreach ($values as $value) {
                    if ($this->checks->claim('telemetry label/value', $label.':'.$value, $id, $node['class'].'::telemetryLabels')) {
                        $telemetry[$label][] = $value;
                    }
                }
            }
        }

        $families = new EventFamilyRegistry([...EventFamilyRegistry::withDefaults()->all(), ...$eventFamilies]);
        foreach ($enabled as $id => $node) {
            foreach ($node['declarations']['eventSubscriptions'] ?? [] as $subscription) {
                $this->checks->checkClass($id, $node, 'eventSubscriptions', $subscription->handler, IntegrationEventHandler::class);

                if (class_exists($subscription->handler) && ! new ReflectionClass($subscription->handler)->isInstantiable()) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventSubscription handler must be concrete";
                }
                foreach ($subscription->families as $key) {
                    $family = $families->findFamily($key);

                    if (! $family instanceof EventFamily || $family->wireType === null || $family->recipientPolicy !== $subscription->recipientPolicy) {
                        $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventSubscription requires exact family and recipient policy";
                    }
                }

                if ($this->checks->claim('event subscription', $subscription->key, $id, $node['class'].'::eventSubscription '.$subscription->handler)) {
                    $subscriptions[$subscription->key] = $subscription;
                }
            }
        }

        ksort($telemetry, SORT_STRING);
        foreach ($telemetry as &$values) {
            sort($values, SORT_STRING);
        }
        ksort($deliveries, SORT_STRING);
        ksort($deliveryOwners, SORT_STRING);

        return [
            'outboxConsumers' => $outboxConsumers,
            'eventFamilies' => $eventFamilies,
            'telemetryLabels' => $telemetry,
            'deliveries' => $deliveries,
            'deliveryOwners' => $deliveryOwners,
            'eventSchemas' => $eventSchemas,
            'eventSubscriptions' => $subscriptions,
            'searchProjections' => $searchProjections,
            'auditSinks' => $auditSinks,
        ];
    }

    private function positiveVersion(mixed $version): bool
    {
        return is_int($version) && $version > 0;
    }
}
