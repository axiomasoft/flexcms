<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Contributions;

use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Pipeline\ProjectSearchDocument;
use Chatom\Forum\Internal\Repair\ForumSearchRebuilder;
use Chatom\Forum\Search\Internal\Services\ProjectForumSearchChanges;
use Chatom\Forum\Search\Internal\Services\RetractPrivateChannelSearch;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Data\RebuilderDefinition;
use Packman\Attributes\Internal;

/** Search projection stages and the search rebuilder. */
#[Internal]
final class ForumSearchContribution
{
    public static function register(PluginRegistrar $registrar): void
    {
        foreach (self::messageStages() as $stage) {
            $registrar->stage($stage);
        }

        $registrar->rebuilder(new RebuilderDefinition('PRJ-FORUM-SEARCH', ForumSearchRebuilder::class));
    }

    /**
     * @return list<StageDefinition>
     */
    public static function messageStages(): array
    {
        return [
            StageDefinition::make('forum.project-search')->for('message.send', 'message.edit', 'message.delete')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: ForumPlugin::TYPE)->handledBy(ProjectSearchDocument::class),
            StageDefinition::make('forum.project-owned-search')->for(ForumPlugin::ACCEPT_ANSWER, ForumPlugin::CAST_VOTE, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST)
                ->in(Phase::Project)->effects(Effects::Db)->handledBy(ProjectForumSearchChanges::class),
            StageDefinition::make('forum.retract-private-search')->for('channel.update')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: ForumPlugin::TYPE)->handledBy(RetractPrivateChannelSearch::class),
        ];
    }
}
