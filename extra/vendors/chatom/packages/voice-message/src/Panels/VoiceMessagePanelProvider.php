<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Panels;

use Packman\Attributes\Internal;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Data\Panel\PanelSlot;

/** Headless Packman panel provider and descriptor for Chatom voice-message. */
#[Internal('Registered with Packman PanelExtensionBridge by VoiceMessagePlugin.')]
final class VoiceMessagePanelProvider extends BuilderPanelProvider implements PanelProvider
{
    /** @var list<string> */
    private const array SUPPORTED_ACTIONS = ['view', 'configure_probe'];

    public static function getId(): string
    {
        return 'chatom-voice-message';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Chatom Voice Messages')
            ->description('Headless administration surface for voice-message media probe limits and waveform envelopes.')
            ->slots([
                new PanelSlot(
                    id: 'chatom.voice-message.probe',
                    settings: ['timeout_seconds', 'max_bytes', 'peaks', 'max_seconds'],
                    defaults: [
                        'timeout_seconds' => 15.0,
                        'max_bytes' => 26_214_400,
                        'peaks' => 64,
                        'max_seconds' => 300,
                    ],
                ),
            ]);
    }

    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor(
            version: 'panel/1',
            key: 'chatom.voice-message',
            owningModule: 'axiomasoft/chatom-voice-message',
            requiredCapability: null,
            supportedActions: self::SUPPORTED_ACTIONS,
            label: 'Chatom Voice Messages',
        );
    }

    public function access(PanelContext $context, PanelReference $panel): PanelAccess
    {
        if ($context->actorKind === 'guest' || ($context->actorKind === 'user' && ($context->actorId === null || $context->actorId === ''))) {
            return new PanelAccess(view: false, actions: [], reason: 'Authentication required.');
        }

        return new PanelAccess(view: true, actions: self::SUPPORTED_ACTIONS, reason: null);
    }
}
