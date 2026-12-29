<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Contributions;

use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Contributions\ForumOperationStages;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Pipeline\AuthorizeRead;
use Chatom\Forum\ReadState\Internal\Pipeline\PersistMarkRead;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** MARK_READ and its authorize, reauthorize and persist stages. */
#[Internal]
final class ForumReadStateContribution
{
    public static function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->operation(OperationDefinition::make(ForumPlugin::MARK_READ)->command(MarkTopicReadCommand::class))
            ->stage(ForumOperationStages::authorize('forum.authorize-read', AuthorizeRead::class, ForumPlugin::MARK_READ))
            ->stage(ForumOperationStages::reauthorize('forum.reauthorize-read', AuthorizeRead::class, ForumPlugin::MARK_READ))
            ->stage(ForumOperationStages::persist('forum.persist-mark-read', PersistMarkRead::class, ForumPlugin::MARK_READ));
    }
}
