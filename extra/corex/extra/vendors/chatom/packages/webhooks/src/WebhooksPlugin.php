<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\PrunerDefinition;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Webhooks\Configuration\WebhooksOptions;
use Chatom\Webhooks\Diagnostics\WebhooksDoctorCheck;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Errors\WebhooksProblemDefinitions;
use Chatom\Webhooks\Internal\Console\DisableEndpointCommand;
use Chatom\Webhooks\Internal\Console\EgressProfileCommand;
use Chatom\Webhooks\Internal\Console\ListEndpointsCommand;
use Chatom\Webhooks\Internal\Console\RedriveCommand;
use Chatom\Webhooks\Internal\Console\RegisterEndpointCommand;
use Chatom\Webhooks\Internal\Console\RetryDeliveriesCommand;
use Chatom\Webhooks\Internal\Console\RotateEndpointCommand;
use Chatom\Webhooks\Internal\Console\ShowEndpointCommand;
use Chatom\Webhooks\Internal\Plugin\WebhookBacklogDoctorSlice;
use Chatom\Webhooks\Internal\Plugin\WebhookDeliveryPruner;
use Chatom\Webhooks\Internal\Plugin\WebhookPurgeGuard;
use Chatom\Webhooks\Internal\Plugin\WebhookWorkerDoctorSlice;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Chatom\Webhooks\Internal\Sections\EgressProfilesSection;
use Chatom\Webhooks\Internal\Sections\WebhooksSection;
use Chatom\Webhooks\Internal\Sections\WebhookStorageSection;
use Chatom\Webhooks\Internal\Services\EgressProfileDoctorSlice;
use Chatom\Webhooks\Internal\Services\WebhookFanout;
use Chatom\Webhooks\Panels\WebhooksPanelProvider;
use Chatom\Webhooks\Schema\WebhooksSchemaSets;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Concerns\Composition\ProvidesPanels;
use Packman\Extensions\Concerns\Configuration\Configurable;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Webhook schema, durable fanout, retention, diagnostics and bounded telemetry labels. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class WebhooksPlugin implements ChatomExtension, ExtensionPlugin, WithConfiguration, WithDiagnostics, WithPanels, WithSchema, WithSlots
{
    use Configurable;
    use ContributesToSlots;
    use OwnsSchema;
    use ProvidesDiagnostics;
    use ProvidesPanels;

    public const string ID = 'chatom.webhooks';

    public const array CONFIG_SECTIONS = [WebhooksSection::class, WebhookStorageSection::class, EgressProfilesSection::class];

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(
            id: 'chatom.webhooks',
            version: '1.0.0',
            requires: ['chatom.core'],
            resourceRoot: dirname(__FILE__, 2).'/resources',
        );
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(new ConfigSectionDefinition('chatom-webhooks', WebhooksSection::class), new ConfigSectionDefinition('chatom-webhooks.storage', WebhookStorageSection::class, readKey: 'chatom-webhooks'), new ConfigSectionDefinition('chatom-webhooks.egress', EgressProfilesSection::class))
            ->schema(new SchemaDefinition('webhooks', WebhooksSchemaComponent::class))
            ->capability(new CapabilityDefinition('webhooks', defaultEnabled: true))
            ->spaceEntity('webhook_endpoint', 'WebhookEndpoint', WebhookStorageSection::MODEL_DEFAULTS['webhook_endpoint'])
            ->spaceEntity('webhook_delivery', 'WebhookDelivery', WebhookStorageSection::MODEL_DEFAULTS['webhook_delivery'])
            ->outboxConsumer(new OutboxConsumerDefinition('webhooks', WebhookFanout::class))
            ->purgeMember(new PurgeMemberDefinition('chatom.webhooks.purge', WebhookPurgeGuard::class))
            ->pruner(new PrunerDefinition('chatom.webhooks.deliveries', WebhookDeliveryPruner::class))
            ->healthCheck(new HealthCheckDefinition('DOC-BACKLOG', WebhookBacklogDoctorSlice::class))
            ->healthCheck(new HealthCheckDefinition('chatom.webhooks.worker', WebhookWorkerDoctorSlice::class))
            ->healthCheck(new HealthCheckDefinition('DOC-EGRESS', EgressProfileDoctorSlice::class))
            ->telemetryLabels('failure_class', ...array_column(SuppressionReason::cases(), 'value'))
            ->commands(new CommandDefinition('chatom:webhooks:retry', RetryDeliveriesCommand::class), new CommandDefinition('chatom:webhooks:redrive', RedriveCommand::class), new CommandDefinition('chatom:webhooks:egress-profile', EgressProfileCommand::class), new CommandDefinition('chatom:webhooks:register', RegisterEndpointCommand::class), new CommandDefinition('chatom:webhooks:list', ListEndpointsCommand::class), new CommandDefinition('chatom:webhooks:show', ShowEndpointCommand::class), new CommandDefinition('chatom:webhooks:rotate', RotateEndpointCommand::class), new CommandDefinition('chatom:webhooks:disable', DisableEndpointCommand::class));
    }

    public function configRoot(): string
    {
        return 'chatom-webhooks';
    }

    public function defaultConfigPath(): string
    {
        return dirname(__FILE__, 2).'/config/chatom-webhooks.php';
    }

    public function optionsClass(): string
    {
        return WebhooksOptions::class;
    }

    /** @return list<array{slot: class-string, id: string, key: string, implementation: class-string}> */
    public function slotContributions(): array
    {
        return [[
            'slot' => OutboxConsumer::class,
            'id' => 'webhooks.fanout',
            'key' => 'webhooks',
            'implementation' => WebhookFanout::class,
        ]];
    }

    public function tablePrefix(): string
    {
        return 'chatom';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return ['webhook_endpoints', 'webhook_deliveries'];
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [WebhooksSchemaSets::class];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [WebhooksSchemaComponent::class];
    }

    /** @return list<class-string> */
    public function healthChecks(): array
    {
        return [WebhooksDoctorCheck::class];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [WebhooksPanelProvider::class];
    }

    /** @return list<class-string> */
    public function problemProviders(): array
    {
        return [WebhooksProblemDefinitions::class];
    }
}
