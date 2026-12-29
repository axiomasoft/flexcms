<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Contributions;

use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Contributions\ForumOperationStages;
use Chatom\Forum\Internal\Pipeline\LockPostAuthority;
use Chatom\Forum\Internal\Repair\ForumVoteRebuilder;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Pipeline\AuthorizeVote;
use Chatom\Forum\Votes\Internal\Pipeline\PersistCastVote;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Data\RebuilderDefinition;
use Packman\Attributes\Internal;

/** CAST_VOTE and the vote projection rebuilder. */
#[Internal]
final class ForumVoteContribution
{
    public static function register(PluginRegistrar $registrar): void
    {
        $registrar->stage(StageDefinition::make('forum.reauthorize-post-vote')->for(ForumPlugin::CAST_VOTE)->in(Phase::Reauthorize)->after('forum.reauthorize-vote')->handledBy(LockPostAuthority::class));
        $registrar
            ->rebuilder(new RebuilderDefinition('PRJ-FORUM-VOTE', ForumVoteRebuilder::class))
            ->operation(OperationDefinition::make(ForumPlugin::CAST_VOTE)->command(CastVoteCommand::class))
            ->stage(ForumOperationStages::authorize('forum.authorize-vote', AuthorizeVote::class, ForumPlugin::CAST_VOTE))
            ->stage(ForumOperationStages::reauthorize('forum.reauthorize-vote', AuthorizeVote::class, ForumPlugin::CAST_VOTE))
            ->stage(ForumOperationStages::persist('forum.persist-cast-vote', PersistCastVote::class, ForumPlugin::CAST_VOTE));
    }
}
