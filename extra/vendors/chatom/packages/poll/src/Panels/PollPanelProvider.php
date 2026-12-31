<?php

declare(strict_types=1);

namespace Chatom\Poll\Panels;

use Packman\Attributes\Internal;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Data\Panel\PanelSlot;

/** Headless Packman panel provider and descriptor for Chatom polls. */
#[Internal('Registered with Packman PanelExtensionBridge by PollPlugin.')]
final class PollPanelProvider extends BuilderPanelProvider implements PanelProvider
{
    /** @var list<string> */
    private const array SUPPORTED_ACTIONS = ['view', 'close_poll', 'rebuild_tally'];

    public static function getId(): string
    {
        return 'chatom-poll';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Chatom Polls')
            ->description('Headless administration surface for message polls and vote tally repair.')
            ->slots([
                new PanelSlot(
                    id: 'chatom.poll.tally',
                    settings: ['allow_tally_repair'],
                    defaults: ['allow_tally_repair' => true],
                ),
            ]);
    }

    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor(
            version: 'panel/1',
            key: 'chatom.poll',
            owningModule: 'axiomasoft/chatom-poll',
            requiredCapability: null,
            supportedActions: self::SUPPORTED_ACTIONS,
            label: 'Chatom Polls',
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
