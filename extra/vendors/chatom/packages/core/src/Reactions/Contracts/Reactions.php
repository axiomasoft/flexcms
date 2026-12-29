<?php

declare(strict_types=1);

namespace Chatom\Reactions\Contracts;

use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\ReactionSummary;
use Chatom\Reactions\Data\ReactionView;
use Chatom\Reactions\Data\RemoveReaction;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Reactions
{
    public function add(AddReaction $command): void;

    public function remove(RemoveReaction $command): void;

    /** @return list<ReactionView> */
    public function summary(ReactionSummary $query): array;
}
