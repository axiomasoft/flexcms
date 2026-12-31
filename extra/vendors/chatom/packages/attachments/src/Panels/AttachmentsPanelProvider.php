<?php

declare(strict_types=1);

namespace Chatom\Attachments\Panels;

use Packman\Attributes\Internal;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Data\Panel\PanelSlot;

/** Headless Packman panel provider and descriptor for Chatom attachments. */
#[Internal('Registered with Packman PanelExtensionBridge by AttachmentsPlugin.')]
final class AttachmentsPanelProvider extends BuilderPanelProvider implements PanelProvider
{
    /** @var list<string> */
    private const array SUPPORTED_ACTIONS = ['view', 'configure_limits', 'sweep_staged'];

    public static function getId(): string
    {
        return 'chatom-attachments';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Chatom Attachments')
            ->description('Headless administration surface for attachment storage, media kinds, and upload size limits.')
            ->requiredCapabilities(['attachments'])
            ->slots([
                new PanelSlot(
                    id: 'chatom.attachments.storage',
                    settings: ['disk', 'allowed_types', 'max_size'],
                    defaults: [
                        'disk' => null,
                        'allowed_types' => [],
                        'max_size' => ['default' => 26_214_400],
                    ],
                ),
            ]);
    }

    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor(
            version: 'panel/1',
            key: 'chatom.attachments',
            owningModule: 'axiomasoft/chatom-attachments',
            requiredCapability: 'attachments',
            supportedActions: self::SUPPORTED_ACTIONS,
            label: 'Chatom Attachments',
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
