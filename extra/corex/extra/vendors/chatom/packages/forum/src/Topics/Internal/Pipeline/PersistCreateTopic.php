<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Pipeline\Facts\ResolvedTaxonomy;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTopicTagStoreRepository;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicStoreRepository;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * forum.create-topic / Persist: opens a forum topic atomically inside the operation's space transaction. It creates a
 * forum_topic channel (title carried on the create — no follow-up update), inserts the chatom_forum_topics sidecar row
 * with a slug uniquely derived from the title, sends the first post THROUGH Messages::send (so it traverses the send
 * pipeline and writes the Outbox — never a raw Message::create), then stamps forum_topics.first_message_id.
 *
 * A failure at any step rolls the channel and topic back whole — no orphans. The slug unique index is the source of
 * truth: the availability probe is only an optimisation for the common sequential-duplicate case; a rare concurrent
 * race is caught and retried with a freshly derived slug. Each attempt runs in its own savepoint, so a unique
 * violation never poisons the operation's transaction.
 */
#[Internal]
final readonly class PersistCreateTopic implements Stage
{
    /**
     * Bound on slug re-derivation when a concurrent create grabs the same slug between our availability probe and
     * our INSERT, so a non-slug unique failure cannot loop forever.
     */
    private const int MAX_SLUG_ATTEMPTS = 5;

    public function __construct(
        private Channels $channels,
        private Messages $messages,
        private ActorDirectory $actors,
        private ForumTopicReadRepository $topics,
        private ForumTopicStoreRepository $store,
        private ForumTopicTagStoreRepository $topicTags,
        private SpaceTransactions $transactions,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof CreateTopicCommand);

        $taxonomy = $context->get(ResolvedTaxonomy::class);
        $base = $this->slugBase($command->title);
        $attempt = 1;

        while (true) {
            try {
                $slug = $attempt === 1 ? $this->availableSlug($base) : $this->conflictSlug($base);
                $context->put($this->open($context, $command, $slug, $taxonomy));

                return;
            } catch (UniqueConstraintViolationException $exception) {
                // A concurrent topic claimed this slug between the availability probe and our INSERT. The attempt's
                // savepoint rolled back (no orphan channel/topic) — re-derive against the now-committed competitor
                // and retry, bounded so a non-slug unique violation can't spin forever.
                if ($attempt >= self::MAX_SLUG_ATTEMPTS) {
                    throw $exception;
                }

                $attempt++;
            }
        }
    }

    /**
     * One atomic attempt: create the channel (title included), insert the sidecar row with $slug and the resolved
     * category, apply the validated tag set, send the first post through the pipeline, stamp the pointer.
     */
    private function open(OperationContext $context, CreateTopicCommand $command, string $slug, ResolvedTaxonomy $taxonomy): ForumTopic
    {
        return $this->transactions->run($context->space(), function () use ($context, $command, $slug, $taxonomy): ForumTopic {
            $space = $context->space();
            $author = $this->actors->refOf($command->author);
            $channel = $this->channels->create(new CreateChannel(
                type: ForumPlugin::TYPE,
                createdBy: $author,
                space: $space,
                name: $command->title,
                title: $command->title,
            ));

            $topic = $this->store->create([
                'channel_id' => $channel->id->value,
                'slug' => $slug,
                'forum_mode' => $command->forumMode,
                'category_id' => $taxonomy->category instanceof ForumCategory ? (string) $taxonomy->category->id : null,
            ]);

            $this->topicTags->sync(
                channelId: $channel->id->value,
                tagIds: $taxonomy->tags->map(static fn (ForumTag $tag): string => (string) $tag->id)->all(),
            );

            $message = $this->messages->send(new SendMessage(
                channel: $channel->id,
                sender: $author,
                content: $command->content ?? MessageDocument::fromPlainText($command->body),
                space: $space,
            ));

            return $this->store->update(
                topic: $topic,
                attributes: ['first_message_id' => $message->message->id->value],
            );
        });
    }

    private function slugBase(string $title): string
    {
        $base = Str::slug($title);

        return $base === '' ? 'topic' : substr($base, 0, 255);
    }

    /**
     * The first free slug for $base by optimistic probe: base, base-2, base-3, … Handles the common
     * sequential-duplicate case in at most two queries (one existence check for the unique fast path,
     * one prefix lookup on collision); the rare concurrent race is caught and retried in handle().
     */
    private function availableSlug(string $base): string
    {
        if (! $this->topics->slugExists($base)) {
            return $base;
        }

        // For slugs shorter than 245 chars, every `base-N` shares the prefix `base-`.
        // For near-255-char titles where `substr($base, 0, 255 - strlen($ending))` truncates $base,
        // query the common prefix up to 244 chars so all truncated variants are captured in one scan.
        $lookupPrefix = strlen($base) <= 245 ? $base.'-' : substr($base, 0, 244);
        $taken = array_fill_keys($this->topics->existingSlugsWithPrefix($lookupPrefix), true);

        $suffix = 2;
        while (true) {
            $ending = '-'.$suffix;
            $candidate = substr($base, 0, 255 - strlen($ending)).$ending;

            if (! isset($taken[$candidate])) {
                return $candidate;
            }

            $suffix++;
        }
    }

    /**
     * A concurrent create can observe the same base-N as this retry. A random suffix is free for each of them.
     * The sequential probe still returns base, base-2, base-3 when it can see the committed row.
     */
    private function conflictSlug(string $base): string
    {
        $suffix = strtolower(Str::random(8));
        $remainingLength = 255 - strlen($suffix) - 1;

        return $remainingLength > 0 ? substr($base, 0, $remainingLength).'-'.$suffix : $suffix;
    }
}
