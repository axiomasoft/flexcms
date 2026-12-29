<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Views;

use ArrayObject;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Documents\Internal\Services\PublicDocumentProjection;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Internal\MessageExtensionResolver;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Reactions\Internal\Views\ReactionViewMapper;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Storage\Data\FileReference;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MessageViewMapper
{
    /** Set on a message whose content a replay frame withheld: its files are not read back either. */
    public const string WITHHELD_RELATION = 'chatom_withheld';

    public function __construct(
        private ReactionViewMapper $reactions,
        private MessageExtensionResolver $nodes,
        private ActorDirectory $actors,
        private Capabilities $capabilities,
        private FilelessMessages $fileless,
        private PublicDocumentProjection $publicDocuments,
    ) {}

    /** A message this run created without files in its command has none, so reading it back asks no provider. */
    public function markFileless(Message $message): void
    {
        $this->fileless->mark($message);
    }

    public function canonicalDocument(Message $message): MessageDocument
    {
        $content = $message->content;

        return MessageDocument::fromArray(is_array($content) ? $content : ['type' => 'doc', 'content' => []]);
    }

    /**
     * @param  iterable<int, Message>  $messages
     * @return array<array-key, MessageDocument>
     */
    public function canonicalDocuments(iterable $messages): array
    {
        $documents = [];

        foreach ($messages as $message) {
            $documents[Values::string($message->getKey())] = $this->canonicalDocument($message);
        }

        return $documents;
    }

    /** @param list<ResolvedExtension>|null $resolvedNodes */
    public function map(Message $message, Space $space, ?array $resolvedNodes = null, bool $loadContributions = true, ?MessageDocument $canonical = null): MessageView
    {
        $canonical ??= $this->canonicalDocument($message);
        $contributions = $loadContributions ? $this->contributions($space, [$message]) : [];

        return $this->view(
            message: $message,
            canonical: $canonical,
            nodes: $resolvedNodes ?? $this->nodes->resolve(message: $message, space: $space->getId(), document: $canonical),
            contributions: $contributions[Values::string($message->getKey())] ?? [],
            files: $loadContributions ? $this->files($space, [$message]) : null,
        );
    }

    /**
     * @param  list<ResolvedExtension>  $nodes
     * @param  array<string, mixed>  $contributions
     * @param  array<string, list<FileReference>>|null  $files  null = no files capability or provider for the space
     */
    private function view(Message $message, MessageDocument $canonical, array $nodes, array $contributions, ?array $files): MessageView
    {
        $projected = $this->publicDocuments->document($canonical);
        $summary = $this->reactionSummary($message->reaction_summary);
        $sender = ActorRef::of($message->sender_type, $message->sender_id);

        return new MessageView(
            id: MessageId::from(Values::string($message->getKey())),
            channel: ChannelId::from($message->channel_id),
            sender: $sender,
            type: $message->type,
            status: $message->status,
            content: $projected,
            body: $projected === $canonical ? Values::string($message->body) : (new PlainTextRenderer)->render($projected),
            silent: (bool) $message->getAttribute('silent'),
            replyTo: $this->id($message->reply_to_id),
            parent: $this->id($message->parent_id),
            reactions: $this->reactions->summary(is_array($summary) ? $summary : []),
            clientMessageId: $this->nullableString($message->getAttribute('client_message_id')),
            position: Values::integer($message->position),
            revision: Values::integer($message->revision),
            extraData: $this->array($message->getAttribute('extra_data')),
            nodes: $this->publicDocuments->resolved($nodes, $canonical),
            contributions: $contributions,
            extra: [],
            editedAt: $this->date($message->getAttribute('edited_at')),
            createdAt: $this->date($message->getAttribute('created_at')) ?? new DateTimeImmutable('@0'),
            updatedAt: $this->date($message->getAttribute('updated_at')) ?? new DateTimeImmutable('@0'),
            reactionSummary: is_array($summary) ? $summary : null,
            senderKind: $this->senderKind($sender),
            attachments: $files === null ? null : ($files[Values::string($message->getKey())] ?? []),
            threadRoot: $this->id($message->thread_root_id),
        );
    }

    private function senderKind(ActorRef $sender): ?ActorKind
    {
        try {
            return $this->actors->kindOf($sender);
        } catch (UnknownActorTypeException) {
            // A retired provider must not make existing history unreadable.
            return null;
        }
    }

    /**
     * @param  array<int, Message>  $messages
     * @param  array<array-key, MessageDocument>|null  $documents  Optional pre-parsed canonical documents keyed by message key
     * @return array<string, MessageView>
     */
    public function mapMany(array $messages, Space $space, bool $loadContributions = true, ?array $documents = null): array
    {
        $documents ??= $this->canonicalDocuments($messages);
        $nodes = $this->nodes->resolveMany(messages: $messages, space: $space->getId(), documents: $documents);
        // One hydrate call per contributor and one provider call per space and page, never one per message.
        $list = array_values($messages);
        $contributions = $loadContributions ? $this->contributions($space, $list) : [];
        $files = $loadContributions ? $this->files($space, $list) : null;
        $views = [];
        foreach ($messages as $message) {
            $id = Values::string($message->getKey());
            $views[$id] = $this->view(
                message: $message,
                canonical: $documents[$id] ?? $this->canonicalDocument($message),
                nodes: $nodes[$id] ?? [],
                contributions: $contributions[$id] ?? [],
                files: $files,
            );
        }

        return $views;
    }

    /**
     * The files of the messages from the registered provider, or null when the space has no files capability or no
     * plugin provides files. A withheld message and one created without files are not asked.
     *
     * @param  list<Message>  $messages
     * @return array<string, list<FileReference>>|null
     */
    private function files(Space $space, array $messages): ?array
    {
        $source = resolve(PluginContributions::class)->messageFileSource();

        if ($source === null || ! $this->capabilities->enabled(SpaceId::from($space->getId()), Capability::Attachments)) {
            return null;
        }
        $ids = [];

        foreach ($messages as $message) {
            if (! $this->withheld($message) && ! $this->fileless->has($message)) {
                $ids[] = Values::string($message->getKey());
            }
        }

        return $ids === [] ? [] : $source->files($space, $ids);
    }

    /**
     * The fields the plugins contribute to the views of the messages, hydrated once for the page. A message whose
     * content a replay frame withheld is not hydrated.
     *
     * @param  list<Message>  $messages
     * @return array<string, array<string, mixed>>
     */
    private function contributions(Space $space, array $messages): array
    {
        return resolve(PluginContributions::class)->hydrateMessages(
            $space,
            array_values(array_filter($messages, fn (Message $message): bool => ! $this->withheld($message))),
        );
    }

    private function withheld(Message $message): bool
    {
        return $message->relationLoaded(self::WITHHELD_RELATION);
    }

    private function id(mixed $value): ?MessageId
    {
        return is_string($value) || is_int($value) ? MessageId::from($value) : null;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : null;
    }

    /** @return array<string, int|array{count?: int, me?: bool}>|null */
    private function reactionSummary(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $summary = [];
        foreach ($value as $key => $entry) {
            if (! is_array($entry)) {
                $summary[(string) $key] = Values::integer($entry);

                continue;
            }
            $count = [];

            if (array_key_exists('count', $entry)) {
                $count['count'] = Values::integer($entry['count']);
            }

            if (array_key_exists('me', $entry)) {
                $count['me'] = (bool) $entry['me'];
            }
            $summary[(string) $key] = $count;
        }

        return $summary;
    }

    /** @return array<string, mixed>|null */
    private function array(mixed $value): ?array
    {
        return $value instanceof ArrayObject ? Values::record($value->getArrayCopy()) : (is_array($value) ? Values::record($value) : null);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
