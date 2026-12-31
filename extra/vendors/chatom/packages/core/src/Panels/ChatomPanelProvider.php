<?php

declare(strict_types=1);

namespace Chatom\Panels;

use Packman\Attributes\Internal;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Data\Panel\PanelSlot;

/** Headless Packman panel provider and descriptor for Chatom core spaces, channels, and messages. */
#[Internal('Registered with Packman PanelExtensionBridge by ChatomCorePlugin.')]
final class ChatomPanelProvider extends BuilderPanelProvider implements PanelProvider
{
    /** @var list<string> */
    private const array SUPPORTED_ACTIONS = ['view', 'manage_channels', 'manage_members', 'moderate_messages'];

    public static function getId(): string
    {
        return 'chatom';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Chatom Spaces & Channels')
            ->description('Headless administration surface for Chatom spaces, channels, members, and message policies.')
            ->slots([
                new PanelSlot(
                    id: 'chatom.messages',
                    settings: ['max_length', 'max_nodes', 'max_content_bytes', 'max_depth'],
                    defaults: [
                        'max_length' => 4000,
                        'max_nodes' => 5000,
                        'max_content_bytes' => 65536,
                        'max_depth' => 64,
                    ],
                ),
                new PanelSlot(
                    id: 'chatom.pagination',
                    settings: ['default_limit', 'max_limit'],
                    defaults: [
                        'default_limit' => 50,
                        'max_limit' => 100,
                    ],
                ),
            ]);
    }

    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor(
            version: 'panel/1',
            key: 'chatom.core',
            owningModule: 'axiomasoft/chatom',
            requiredCapability: null,
            supportedActions: self::SUPPORTED_ACTIONS,
            label: 'Chatom Spaces & Channels',
        );
    }

    public function access(PanelContext $context, PanelReference $panel): PanelAccess
    {
        if ($context->actorId === null || $context->actorId === '' || $context->actorKind === 'guest') {
            return new PanelAccess(view: false, actions: [], reason: 'Authentication required.');
        }

        return new PanelAccess(view: true, actions: self::SUPPORTED_ACTIONS, reason: null);
    }
}
