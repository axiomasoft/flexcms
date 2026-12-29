<?php

declare(strict_types=1);

namespace Chatom\Forum\Contracts;

use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Data\ForumTopicView;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ForumTopicReader
{
    /** Unknown and inaccessible topics both return null. */
    public function bySlug(ForumTopicQuery $query): ?ForumTopicView;
}
