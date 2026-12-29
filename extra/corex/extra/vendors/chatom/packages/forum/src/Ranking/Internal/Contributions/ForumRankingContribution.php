<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Contributions;

use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Console\RerankTopicsCommand;
use Chatom\Forum\Internal\Pipeline\MarkTopicNeedsRerank;
use Chatom\Forum\Internal\Repair\ForumRankRebuilder;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Data\RebuilderDefinition;
use Packman\Attributes\Internal;

/** Rerank stages, the rank rebuilder and the rerank command. */
#[Internal]
final class ForumRankingContribution
{
    public static function register(PluginRegistrar $registrar): void
    {
        foreach (self::messageStages() as $stage) {
            $registrar->stage($stage);
        }

        $registrar
            ->rebuilder(new RebuilderDefinition('PRJ-FORUM-RANK', ForumRankRebuilder::class))
            ->commands(new CommandDefinition('chatom:forum:rerank', RerankTopicsCommand::class));
    }

    /**
     * @return list<StageDefinition>
     */
    public static function messageStages(): array
    {
        return [
            // A new post marks its topic for the next rerank in the transaction that stores the post: a crash after the
            // commit cannot leave a post in the stream whose topic was never marked.
            StageDefinition::make('forum.mark-rerank')->for('message.send')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: ForumPlugin::TYPE)->handledBy(MarkTopicNeedsRerank::class),
            // The deleted post and its recoverable dirty marker commit together.
            StageDefinition::make('forum.mark-rerank-deleted')->for('message.delete')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: ForumPlugin::TYPE)->handledBy(MarkTopicNeedsRerank::class),
        ];
    }
}
