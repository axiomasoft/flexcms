<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage;

use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Configuration\VoiceMessageOptions;
use Chatom\VoiceMessage\Diagnostics\VoiceMessageDoctorCheck;
use Chatom\VoiceMessage\Errors\VoiceMessageProblemDefinitions;
use Chatom\VoiceMessage\Internal\FfprobeHealthCheck;
use Chatom\VoiceMessage\Internal\Probes\FfprobeMediaProbe;
use Chatom\VoiceMessage\Internal\Sections\VoiceProbeSection;
use Chatom\VoiceMessage\Internal\Sections\VoiceWaveformSection;
use Chatom\VoiceMessage\Internal\VoiceMessageNode;
use Chatom\VoiceMessage\Panels\VoiceMessagePanelProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Extensions\Concerns\Composition\ProvidesCapabilities;
use Packman\Extensions\Concerns\Composition\ProvidesPanels;
use Packman\Extensions\Concerns\Configuration\Configurable;
use Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics;
use Packman\Extensions\Contracts\Composition\WithCapabilities;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Voice messages: the `chatom.voice-message` node and the probe settings of voice-message uploads. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class VoiceMessagePlugin implements ChatomExtension, ExtensionPlugin, WithCapabilities, WithConfiguration, WithDiagnostics, WithPanels
{
    use Configurable;
    use ProvidesCapabilities;
    use ProvidesDiagnostics;
    use ProvidesPanels;

    public const string ID = 'chatom.voice-message';

    public const array CONFIG_SECTIONS = [VoiceProbeSection::class, VoiceWaveformSection::class];

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(
            id: 'chatom.voice-message',
            version: '1.0.0',
            requires: ['chatom.core'],
            resourceRoot: dirname(__FILE__, 2).'/resources',
        );
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(new ConfigSectionDefinition('chatom-voice-message.probe', VoiceProbeSection::class), new ConfigSectionDefinition('chatom-voice-message.waveform', VoiceWaveformSection::class))
            ->mediaProbe(MediaKind::Voice, FfprobeMediaProbe::class)
            ->node(VoiceMessageNode::definition())
            ->healthCheck(new HealthCheckDefinition('voice-message.ffprobe', FfprobeHealthCheck::class));
    }

    public function configRoot(): string
    {
        return 'chatom-voice-message';
    }

    public function defaultConfigPath(): string
    {
        return dirname(__FILE__, 2).'/config/chatom-voice-message.php';
    }

    public function optionsClass(): string
    {
        return VoiceMessageOptions::class;
    }

    /** @return array<class-string, class-string> */
    public function providedCapabilities(): array
    {
        return [
            MediaProbe::class => FfprobeMediaProbe::class,
        ];
    }

    /** @return list<class-string> */
    public function healthChecks(): array
    {
        return [VoiceMessageDoctorCheck::class];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [VoiceMessagePanelProvider::class];
    }

    /** @return list<class-string> */
    public function problemProviders(): array
    {
        return [VoiceMessageProblemDefinitions::class];
    }
}
