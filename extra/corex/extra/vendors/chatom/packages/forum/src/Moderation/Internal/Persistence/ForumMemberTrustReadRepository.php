<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Models\ForumMemberTrust;
use Packman\Attributes\Internal;

/**
 * Read side of the forum trust-band store: the single-member band lookup behind the
 * ForumTrust service. Opens no transactions and performs no mutations. Absence of a
 * row is a first-class answer (null) — the service, not this repository, decides the
 * default level for a member without a stored band.
 */
#[Internal]
final readonly class ForumMemberTrustReadRepository
{
    /**
     * The stored trust band for a member, or null when the member has none — the
     * canonical lookup the ForumTrust service layers the config default over.
     */
    public function findByMember(ActorRef $memberId): ?ForumMemberTrust
    {
        return ForumMemberTrust::query()->forMember($memberId)->first();
    }
}
