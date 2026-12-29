<?php

declare(strict_types=1);

namespace Chatom\Mentions\Contracts;

use Chatom\Mentions\Data\ListMentions;
use Chatom\Mentions\Data\MentionView;
use Chatom\Support\Data\Page;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Mentions
{
    /** @return Page<MentionView> */
    public function list(ListMentions $query): Page;
}
