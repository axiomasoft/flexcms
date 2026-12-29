<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Documents\Data\MessageDocument;
use Packman\Attributes\Internal;

/**
 * Command describing a forum topic to open: its title, the author, the first
 * post's content and the forum mode. The single input of the forum.create-topic
 * operation — built by the controller from the validated request, never a Request itself.
 *
 * The first post is sent through MessageService::send, so it carries the same
 * content shape a message does: a structured `content` document OR a plain `body`
 * string (the send pipeline wraps a plain string into a single-paragraph
 * document). The author is a Actor object (not an id) so it flows straight into
 * the send command. A client key (the X-Idempotency-Key header) makes a retry replay
 * the topic the first run opened.
 */
#[Internal]
final readonly class CreateTopicCommand
{
    /**
     * @param  array<int, string>  $tagSlugs  the public slugs of the tags to apply
     */
    public function __construct(
        public string $title,
        public Actor $author,
        public string $body = '',
        public ?MessageDocument $content = null,
        public string $forumMode = 'flat',
        public ?string $categorySlug = null,
        public array $tagSlugs = [],
        public ?string $clientKey = null,
    ) {}
}
