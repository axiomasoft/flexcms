<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Events;

use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventFamily;
use Chatom\Forum\ForumPlugin;
use Packman\Attributes\Internal;

/** Domain transitions produce facts; Record serializes integration events; delivery owns attempts. */
#[Internal]
final class ForumEventCatalogue
{
    /** @return list<EventFamily> */
    public static function families(): array
    {
        $families = [];
        foreach ([
            'topic.created' => ['channel', EventRecipientPolicy::Channel],
            'answer.accepted' => ['none', EventRecipientPolicy::Channel],
            'vote.changed' => ['none', EventRecipientPolicy::Channel],
            'post.hidden' => ['message', EventRecipientPolicy::Channel],
            'post.restored' => ['message', EventRecipientPolicy::Channel],
            'flag.created' => ['none', EventRecipientPolicy::Moderators],
            'flag.resolved' => ['none', EventRecipientPolicy::Moderators],
            'subscription.changed' => ['none', EventRecipientPolicy::Actor],
            'subscription.deleted' => ['none', EventRecipientPolicy::Actor],
            'read.advanced' => ['watermark', EventRecipientPolicy::Actor],
        ] as $name => [$revision, $policy]) {
            $key = 'chatom.forum.'.$name;
            $families[] = new EventFamily($key, $key, EventKind::DomainFact,
                $policy === EventRecipientPolicy::Channel ? EventAudience::Shared : EventAudience::Process,
                $key, $revision, 'current public view', owner: ForumPlugin::ID,
                viewerFields: ['viewer', 'viewer_state', 'my_vote', 'voter', 'actor', 'body', 'html', 'note', 'reason'],
                wireType: $key, recipientPolicy: $policy, metadataTombstone: $name === 'post.hidden');
        }

        return $families;
    }
}
