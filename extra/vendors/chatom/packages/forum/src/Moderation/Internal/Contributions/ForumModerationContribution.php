<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Contributions;

use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Contributions\ForumOperationStages;
use Chatom\Forum\Internal\Pipeline\LockPostAuthority;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Pipeline\AuthorizeModeration;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistFlagPost;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistHidePost;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistResolveFlag;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistRestorePost;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** FLAG, HIDE, RESTORE and RESOLVE share one authorize stage and one reauthorize stage. */
#[Internal]
final class ForumModerationContribution
{
    public static function register(PluginRegistrar $registrar): void
    {
        $registrar->stage(StageDefinition::make('forum.reauthorize-post-moderation')->for(ForumPlugin::FLAG_POST, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST, ForumPlugin::RESOLVE_FLAG)->in(Phase::Reauthorize)->after('forum.reauthorize-moderation')->handledBy(LockPostAuthority::class));
        $registrar
            ->operation(OperationDefinition::make(ForumPlugin::FLAG_POST)->command(FlagPostCommand::class))
            ->operation(OperationDefinition::make(ForumPlugin::HIDE_POST)->command(HidePostCommand::class))
            ->operation(OperationDefinition::make(ForumPlugin::RESTORE_POST)->command(RestorePostCommand::class))
            ->operation(OperationDefinition::make(ForumPlugin::RESOLVE_FLAG)->command(ResolveFlagCommand::class))
            ->stage(ForumOperationStages::authorize('forum.authorize-moderation', AuthorizeModeration::class, ForumPlugin::FLAG_POST, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST, ForumPlugin::RESOLVE_FLAG))
            ->stage(ForumOperationStages::reauthorize('forum.reauthorize-moderation', AuthorizeModeration::class, ForumPlugin::FLAG_POST, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST, ForumPlugin::RESOLVE_FLAG))
            ->stage(ForumOperationStages::persist('forum.persist-flag-post', PersistFlagPost::class, ForumPlugin::FLAG_POST))
            ->stage(ForumOperationStages::persist('forum.persist-hide-post', PersistHidePost::class, ForumPlugin::HIDE_POST))
            ->stage(ForumOperationStages::persist('forum.persist-restore-post', PersistRestorePost::class, ForumPlugin::RESTORE_POST))
            ->stage(ForumOperationStages::persist('forum.persist-resolve-flag', PersistResolveFlag::class, ForumPlugin::RESOLVE_FLAG));
    }
}
