<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\MessageType;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

/** Shared guards for forum message validation stages. */
#[Internal]
trait GatesForumPosts
{
    /**
     * Whether this send is a gate-relevant forum post: a regular message on the
     * configured forum space. Everything else (chat spaces, system messages) is out of
     * scope and the gate passes it through.
     */
    protected function gatesThisSend(MessagePipeData $data): bool
    {
        if ($data->type() !== MessageType::Regular) {
            return false;
        }

        return $data->space() === $this->forumSpace();
    }

    /**
     * Whether this edit targets a forum post in the configured forum space.
     */
    protected function gatesThisEdit(OperationContext $context): bool
    {
        return $context->operation() === 'message.edit'
            && $context->space()->value === $this->forumSpace();
    }

    /**
     * The canonical document of the send: the caller's content, or the plaintext body
     * wrapped into a single-paragraph doc (the same back-compat wrap the core pipeline
     * applies), so a gate can inspect a document regardless of how the caller sent it.
     */
    protected function documentOf(MessagePipeData $data): MessageDocument
    {
        return $data->content() ?? MessageDocument::fromPlainText($data->body());
    }

    /**
     * The configured forum space name — the single source every forum reference reads.
     */
    protected function forumSpace(): string
    {
        return resolve(ForumSettings::class)->space;
    }
}
