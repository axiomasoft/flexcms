<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Configuration\AttachmentsOptions;
use Chatom\Attachments\Diagnostics\AttachmentsDoctorCheck;
use Chatom\Attachments\Errors\AttachmentsProblemDefinitions;
use Chatom\Attachments\Internal\Console\SweepAttachmentsCommand;
use Chatom\Attachments\Internal\Drivers\FlysystemDriverFactory;
use Chatom\Attachments\Internal\ImageNode;
use Chatom\Attachments\Internal\Models\DefaultAttachment;
use Chatom\Attachments\Internal\Pipeline\PersistAttachments;
use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Attachments\Internal\Plugin\AttachmentFileSource;
use Chatom\Attachments\Internal\Plugin\AttachmentMessageContribution;
use Chatom\Attachments\Internal\Plugin\AttachmentPurgeMember;
use Chatom\Attachments\Internal\Plugin\AttachmentsCapabilityEvaluator;
use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Attachments\Internal\Sections\AttachmentsSection;
use Chatom\Attachments\Internal\Services\AttachmentsSignedUrlCheck;
use Chatom\Attachments\Models\Attachment;
use Chatom\Attachments\Panels\AttachmentsPanelProvider;
use Chatom\Attachments\Schema\AttachmentsSchemaSets;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Http\RouteContribution;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Storage\Contracts\MessageFileSource;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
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
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Uploads, message attachments, the `attachments` capability and the `chatom.image` node. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AttachmentsPlugin implements ChatomExtension, ExtensionPlugin, WithCapabilities, WithConfiguration, WithDiagnostics, WithPanels, WithSchema, WithSlots
{
    use Configurable;
    use ContributesToSlots;
    use OwnsSchema;
    use ProvidesCapabilities;
    use ProvidesDiagnostics;
    use ProvidesPanels;

    public const string ID = 'chatom.attachments';

    public const array CONFIG_SECTIONS = [AttachmentsSection::class];

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(
            id: 'chatom.attachments',
            version: '1.0.0',
            requires: ['chatom.core'],
            resourceRoot: dirname(__FILE__, 2).'/resources',
        );
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(new ConfigSectionDefinition('chatom-attachments', AttachmentsSection::class))
            ->schema(new SchemaDefinition('attachments', AttachmentsSchemaComponent::class))
            ->capability(new CapabilityDefinition(
                'attachments',
                AttachmentsCapabilityEvaluator::class,
                defaultEnabled: true,
                diagnosticCode: 'CAP-ATT-001',
                remediation: 'Set chatom.models.attachment to an existing model class or disable attachments on the space.',
            ))
            ->spaceEntity('attachment', 'Attachment', Attachment::class, defaultModel: DefaultAttachment::class)
            ->messageContributor(new MessageContributorDefinition('attachments', AttachmentMessageContribution::class, fields: []))
            ->messageFiles(AttachmentFileSource::class)
            ->purgeMember(new PurgeMemberDefinition('chatom.attachments.purge', AttachmentPurgeMember::class))
            ->stage(StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)
                ->after(CoreStages::PARSE_MENTIONS)->before(CoreStages::CONTENT_FILTERS)->handledBy(ValidateAttachments::class))
            ->stage(StageDefinition::make('attachments.persist')->for('message.send')->in(Phase::Project)->effects(Effects::Db)
                ->after(CoreStages::PERSIST_MENTIONS)->before(CoreStages::ATTACH_NODES)->requires('attachments')->handledBy(PersistAttachments::class))
            ->node(ImageNode::definition())
            ->driver(DriverKind::Storage, 'flysystem', FlysystemDriverFactory::class, default: true)
            ->routeGroup(new RouteContribution('chatom.attachments.api', dirname(__FILE__, 2).'/routes/api.php'))
            ->healthCheck(new HealthCheckDefinition('attachments.signed-url', AttachmentsSignedUrlCheck::class))
            ->commands(new CommandDefinition('chatom:attachments:sweep', SweepAttachmentsCommand::class));
    }

    public function configRoot(): string
    {
        return 'chatom-attachments';
    }

    public function defaultConfigPath(): string
    {
        return dirname(__FILE__, 2).'/config/chatom-attachments.php';
    }

    public function optionsClass(): string
    {
        return AttachmentsOptions::class;
    }

    /** @return array<class-string, class-string> */
    public function providedCapabilities(): array
    {
        return [
            MessageFileSource::class => AttachmentFileSource::class,
        ];
    }

    /** @return list<array{slot: class-string, id: string, key: string, implementation: class-string}> */
    public function slotContributions(): array
    {
        return [[
            'slot' => DriverFactory::class,
            'id' => 'storage.flysystem',
            'key' => 'storage.flysystem',
            'implementation' => FlysystemDriverFactory::class,
        ]];
    }

    public function tablePrefix(): string
    {
        return 'chatom';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return ['attachments'];
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [AttachmentsSchemaSets::class];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [AttachmentsSchemaComponent::class];
    }

    /** @return list<class-string> */
    public function healthChecks(): array
    {
        return [AttachmentsDoctorCheck::class];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [AttachmentsPanelProvider::class];
    }

    /** @return list<class-string> */
    public function problemProviders(): array
    {
        return [AttachmentsProblemDefinitions::class];
    }
}
