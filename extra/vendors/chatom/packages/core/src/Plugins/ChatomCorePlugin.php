<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Configuration\ChatomOptions;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Errors\ChatomProblemDefinitions;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Panels\ChatomPanelProvider;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Schema\ChatomSchemaSets;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Contracts\MessageFileSource;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Concerns\Composition\ProvidesCapabilities;
use Packman\Extensions\Concerns\Composition\ProvidesPanels;
use Packman\Extensions\Concerns\Configuration\Configurable;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics;
use Packman\Extensions\Contracts\Composition\WithCapabilities;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Enums\Contributions\Cardinality;
use Packman\Plugins\Enums\Contributions\SlotKind;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/**
 * Code-only Packman extension descriptor for Chatom core (`axiomasoft/chatom`).
 */
#[Api(since: '1.0')]
final readonly class ChatomCorePlugin implements ExtensionPlugin, WithCapabilities, WithConfiguration, WithDiagnostics, WithPanels, WithSchema, WithSlots
{
    use Configurable;
    use ContributesToSlots;
    use OwnsSchema;
    use ProvidesCapabilities;
    use ProvidesDiagnostics;
    use ProvidesPanels;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('chatom.core', '1.0.0');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function configRoot(): string
    {
        return 'chatom';
    }

    public function defaultConfigPath(): string
    {
        return dirname(__DIR__, 2).'/config/chatom.php';
    }

    /** @return class-string<OptionsFactory> */
    public function optionsClass(): string
    {
        return ChatomOptions::class;
    }

    public function tablePrefix(): string
    {
        return 'chatom';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return [
            'agent',
            'audit',
            'channel',
            'member',
            'mention',
            'message',
            'outbox',
            'pin',
            'reaction',
            'receipt',
            'schema',
            'space',
        ];
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [ChatomSchemaSets::class];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [
            CoreSchemaComponent::class,
            AuditSchemaComponent::class,
            RegistrySchemaComponent::class,
        ];
    }

    /** @return array<class-string, string> */
    public function definedCapabilities(): array
    {
        return [
            MessageFileSource::class => Cardinality::OptionalSingle->value,
            MediaProbe::class => Cardinality::Many->value,
        ];
    }

    /** @return array<class-string, array{kind: string, cardinality?: string, shared?: bool}> */
    public function definedSlots(): array
    {
        return [
            DriverFactory::class => [
                'kind' => SlotKind::Handler->value,
                'cardinality' => Cardinality::Many->value,
            ],
            OutboxConsumer::class => [
                'kind' => SlotKind::OutboxConsumer->value,
                'cardinality' => Cardinality::Many->value,
            ],
            HealthCheck::class => [
                'kind' => SlotKind::Contributor->value,
                'cardinality' => Cardinality::Many->value,
            ],
            PackmanHealthCheck::class => [
                'kind' => SlotKind::Contributor->value,
                'cardinality' => Cardinality::Many->value,
            ],
            DoctorCheck::class => [
                'shared' => true,
                'kind' => SlotKind::Contributor->value,
                'cardinality' => Cardinality::Many->value,
            ],
        ];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [ChatomPanelProvider::class];
    }

    /** @return list<class-string> */
    public function problemProviders(): array
    {
        return [ChatomProblemDefinitions::class];
    }
}
