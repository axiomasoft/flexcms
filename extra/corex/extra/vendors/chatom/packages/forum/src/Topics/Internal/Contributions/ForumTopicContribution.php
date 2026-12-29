<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Contributions;

use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Contributions\ForumOperationStages;
use Chatom\Forum\Internal\Pipeline\LockPostAuthority;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Pipeline\AuthorizeAcceptAnswer;
use Chatom\Forum\Topics\Internal\Pipeline\AuthorizeCreateTopic;
use Chatom\Forum\Topics\Internal\Pipeline\CreateTopicReceipts;
use Chatom\Forum\Topics\Internal\Pipeline\PersistAcceptAnswer;
use Chatom\Forum\Topics\Internal\Pipeline\PersistCreateTopic;
use Chatom\Forum\Topics\Internal\Pipeline\ValidateCreateTopic;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** CREATE_TOPIC and ACCEPT_ANSWER, including the post-answer lock recheck. */
#[Internal]
final class ForumTopicContribution
{
    public static function register(PluginRegistrar $registrar): void
    {
        $registrar->stage(StageDefinition::make('forum.reauthorize-post-answer')->for(ForumPlugin::ACCEPT_ANSWER)->in(Phase::Reauthorize)->after('forum.reauthorize-accept-answer')->handledBy(LockPostAuthority::class));
        $registrar
            ->operation(OperationDefinition::make(ForumPlugin::CREATE_TOPIC)->receipts(CreateTopicReceipts::class)->command(CreateTopicCommand::class))
            ->stage(ForumOperationStages::authorize('forum.authorize-create-topic', AuthorizeCreateTopic::class, ForumPlugin::CREATE_TOPIC, 'channel.create'))
            ->stage(ForumOperationStages::reauthorize('forum.reauthorize-create-topic', AuthorizeCreateTopic::class, ForumPlugin::CREATE_TOPIC))
            ->stage(StageDefinition::make('forum.validate-create-topic')->for(ForumPlugin::CREATE_TOPIC)->in(Phase::Validate)->handledBy(ValidateCreateTopic::class))
            ->stage(ForumOperationStages::persist('forum.persist-create-topic', PersistCreateTopic::class, ForumPlugin::CREATE_TOPIC))
            ->operation(OperationDefinition::make(ForumPlugin::ACCEPT_ANSWER)->command(AcceptAnswerCommand::class))
            ->stage(ForumOperationStages::authorize('forum.authorize-accept-answer', AuthorizeAcceptAnswer::class, ForumPlugin::ACCEPT_ANSWER))
            ->stage(ForumOperationStages::reauthorize('forum.reauthorize-accept-answer', AuthorizeAcceptAnswer::class, ForumPlugin::ACCEPT_ANSWER))
            ->stage(ForumOperationStages::persist('forum.persist-accept-answer', PersistAcceptAnswer::class, ForumPlugin::ACCEPT_ANSWER));
    }
}
