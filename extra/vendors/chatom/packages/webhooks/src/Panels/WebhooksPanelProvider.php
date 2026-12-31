<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Panels;

use Packman\Attributes\Internal;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Data\Panel\PanelSlot;

/** Headless Packman panel provider and descriptor for Chatom webhooks. */
#[Internal('Registered with Packman PanelExtensionBridge by WebhooksPlugin.')]
final class WebhooksPanelProvider extends BuilderPanelProvider implements PanelProvider
{
    /** @var list<string> */
    private const array SUPPORTED_ACTIONS = ['view', 'register_endpoint', 'rotate_secret', 'redrive_deliveries'];

    public static function getId(): string
    {
        return 'chatom-webhooks';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Chatom Webhooks')
            ->description('Headless administration surface for signed webhook endpoints, egress profiles, and delivery retries.')
            ->requiredCapabilities(['webhooks'])
            ->slots([
                new PanelSlot(
                    id: 'chatom.webhooks.delivery',
                    settings: ['timeout', 'lease_seconds', 'max_attempts', 'disable_after_failures', 'retention_days'],
                    defaults: [
                        'timeout' => 10,
                        'lease_seconds' => 40,
                        'max_attempts' => 5,
                        'disable_after_failures' => 10,
                        'retention_days' => 30,
                    ],
                ),
            ]);
    }

    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor(
            version: 'panel/1',
            key: 'chatom.webhooks',
            owningModule: 'axiomasoft/chatom-webhooks',
            requiredCapability: 'webhooks',
            supportedActions: self::SUPPORTED_ACTIONS,
            label: 'Chatom Webhooks',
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
