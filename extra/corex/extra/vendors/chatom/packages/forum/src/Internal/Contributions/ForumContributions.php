<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Contributions;

use Chatom\Forum\Moderation\Internal\Contributions\ForumModerationContribution;
use Chatom\Forum\Ranking\Internal\Contributions\ForumRankingContribution;
use Chatom\Forum\ReadState\Internal\Contributions\ForumReadStateContribution;
use Chatom\Forum\Search\Internal\Contributions\ForumSearchContribution;
use Chatom\Forum\Subscriptions\Internal\Contributions\ForumSubscriptionContribution;
use Chatom\Forum\Topics\Internal\Contributions\ForumTopicContribution;
use Chatom\Forum\Votes\Internal\Contributions\ForumVoteContribution;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** Fixed contribution sequence. The same registrar is passed to each concrete register() call. */
#[Internal]
final class ForumContributions
{
    public static function register(PluginRegistrar $registrar, string $packageRoot): void
    {
        ForumFoundationContribution::register($registrar, $packageRoot);
        ForumTopicContribution::register($registrar);
        ForumModerationContribution::register($registrar);
        ForumVoteContribution::register($registrar);
        ForumSubscriptionContribution::register($registrar);
        ForumReadStateContribution::register($registrar);
        ForumSearchContribution::register($registrar);
        ForumRankingContribution::register($registrar);
    }

    /**
     * Message stages in the order ForumPlugin::stages() has always returned.
     *
     * @return list<StageDefinition>
     */
    public static function messageStages(): array
    {
        return [
            ...ForumFoundationContribution::messageStages(),
            ...ForumRankingContribution::messageStages(),
            ...ForumSearchContribution::messageStages(),
        ];
    }
}
