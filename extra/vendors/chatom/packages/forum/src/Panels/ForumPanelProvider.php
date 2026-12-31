<?php

declare(strict_types=1);

namespace Chatom\Forum\Panels;

use Packman\Attributes\Internal;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Data\Panel\PanelSlot;

/** Headless Packman panel provider and descriptor for Chatom forum moderation and taxonomy. */
#[Internal('Registered with Packman PanelExtensionBridge by ForumPlugin.')]
final class ForumPanelProvider extends BuilderPanelProvider implements PanelProvider
{
    /** @var list<string> */
    private const array SUPPORTED_ACTIONS = ['view', 'manage_taxonomy', 'moderate_flags', 'rerank_topics'];

    public static function getId(): string
    {
        return 'chatom-forum';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Chatom Forum')
            ->description('Headless administration surface for forum categories, tags, moderation trust levels, and ranking.')
            ->slots([
                new PanelSlot(
                    id: 'chatom.forum.moderation',
                    settings: ['default_trust_level', 'below_trust_level', 'max_links', 'max_mentions'],
                    defaults: [
                        'default_trust_level' => 100,
                        'below_trust_level' => 10,
                        'max_links' => null,
                        'max_mentions' => null,
                    ],
                ),
            ]);
    }

    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor(
            version: 'panel/1',
            key: 'chatom.forum',
            owningModule: 'axiomasoft/chatom-forum',
            requiredCapability: null,
            supportedActions: self::SUPPORTED_ACTIONS,
            label: 'Chatom Forum',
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
