<?php

declare(strict_types=1);

namespace Chatom\Members\Contracts;

use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\FindMember;
use Chatom\Members\Data\ListMembers;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Data\MuteMember;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Data\UnmuteMember;
use Chatom\Support\Data\Page;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Members
{
    public function add(AddMember $command): MemberView;

    public function remove(RemoveMember $command): void;

    public function changeRole(ChangeMemberRole $command): MemberView;

    public function mute(MuteMember $command): MemberView;

    public function unmute(UnmuteMember $command): MemberView;

    /** The active membership, or null when the actor is not (or no longer) a member. */
    public function find(FindMember $query): ?MemberView;

    /**
     * Active members of a channel in a stable order.
     *
     * @return Page<MemberView>
     */
    public function list(ListMembers $query): Page;
}
