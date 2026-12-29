<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Contributions;

use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Contributions\ForumOperationStages;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Pipeline\AuthorizeSubscription;
use Chatom\Forum\Subscriptions\Internal\Pipeline\PersistDeleteSubscription;
use Chatom\Forum\Subscriptions\Internal\Pipeline\PersistSetSubscription;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** SET and DELETE share one authorize stage and one reauthorize stage. */
#[Internal]
final class ForumSubscriptionContribution
{
    public static function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->operation(OperationDefinition::make(ForumPlugin::SET_SUBSCRIPTION)->command(SetSubscriptionCommand::class))
            ->operation(OperationDefinition::make(ForumPlugin::DELETE_SUBSCRIPTION)->command(DeleteSubscriptionCommand::class))
            ->stage(ForumOperationStages::authorize('forum.authorize-subscription', AuthorizeSubscription::class, ForumPlugin::SET_SUBSCRIPTION, ForumPlugin::DELETE_SUBSCRIPTION))
            ->stage(ForumOperationStages::reauthorize('forum.reauthorize-subscription', AuthorizeSubscription::class, ForumPlugin::SET_SUBSCRIPTION, ForumPlugin::DELETE_SUBSCRIPTION))
            ->stage(ForumOperationStages::persist('forum.persist-set-subscription', PersistSetSubscription::class, ForumPlugin::SET_SUBSCRIPTION))
            ->stage(ForumOperationStages::persist('forum.persist-delete-subscription', PersistDeleteSubscription::class, ForumPlugin::DELETE_SUBSCRIPTION));
    }
}
