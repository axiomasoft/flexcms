<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Poll\Diagnostics\Internal\StoredSourcesHealthCheck;
use Chatom\Poll\Diagnostics\PollDoctorCheck;
use Chatom\Poll\Errors\PollProblemDefinitions;
use Chatom\Poll\Internal\PollNode;
use Chatom\Poll\Internal\Repair\PollTallyRebuilder;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Poll\Panels\PollPanelProvider;
use Chatom\Poll\Schema\PollSchemaSets;
use Chatom\Repair\Data\RebuilderDefinition;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Extensions\Concerns\Composition\ProvidesPanels;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** The `chatom.poll` node, its tables and the tally rebuilder. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PollPlugin implements ChatomExtension, ExtensionPlugin, WithDiagnostics, WithPanels, WithSchema
{
    use OwnsSchema;
    use ProvidesDiagnostics;
    use ProvidesPanels;

    public const string ID = 'chatom.poll';

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(
            id: 'chatom.poll',
            version: '1.0.0',
            requires: ['chatom.core'],
            resourceRoot: dirname(__FILE__, 2).'/resources',
        );
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->schema(new SchemaDefinition('poll', PollSchemaComponent::class))
            ->rebuilder(new RebuilderDefinition('PRJ-POLL-TALLY', PollTallyRebuilder::class))
            ->healthCheck(new HealthCheckDefinition('chatom.poll.stored-sources', StoredSourcesHealthCheck::class))
            ->node(PollNode::definition());
    }

    public function tablePrefix(): string
    {
        return 'chatom';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return ['polls', 'poll_votes'];
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [PollSchemaSets::class];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [PollSchemaComponent::class];
    }

    /** @return list<class-string> */
    public function healthChecks(): array
    {
        return [PollDoctorCheck::class];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [PollPanelProvider::class];
    }

    /** @return list<class-string> */
    public function problemProviders(): array
    {
        return [PollProblemDefinitions::class];
    }
}
