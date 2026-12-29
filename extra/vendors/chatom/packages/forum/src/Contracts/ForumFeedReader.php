<?php

declare(strict_types=1);

namespace Chatom\Forum\Contracts;

use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\Data\ForumTopicView;
use Chatom\Support\Data\Page;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ForumFeedReader
{
    /** @return Page<ForumTopicView> */
    public function paginate(ForumFeedQuery $query): Page;
}
