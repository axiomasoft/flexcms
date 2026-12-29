<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Persistence;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Attachments\Contracts\Internal\FinalizesValidatedAttachments;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Internal;

/**
 * Eloquent-backed attachment store, resolved space-aware. The model class
 * comes from the space's model map (a per-space subclass on its own attachments
 * table, or the shared default Attachment on chatom_attachments), so rows always
 * land in the right schema. Opens no transactions and dispatches no events — the
 * write runs inside the send pipeline's surrounding transaction.
 *
 * Attachments are keyed by message_id alone: the attachments table is per-space
 * (the component baseline creates it under the space's own table map) and carries no
 * space discriminator column — the space is encoded in the physical table, exactly
 * like messages and channels.
 */
#[Internal]
final readonly class EloquentAttachmentStoreRepository implements FinalizesValidatedAttachments
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private ActorDirectory $actors,
        private SpaceTransactions $transactions,
        private ChatManager $manager,
    ) {}

    public function finalizeForMessage(
        string $messageId,
        array $attachments,
        Actor $actor,
        string $channelId,
        ?string $space = null,
    ): void {
        [$model, $resolvedSpace] = $this->query(space: $space);

        if ($attachments === []) {
            $model->newQuery()->where('message_id', $model->getKeyType() === 'int' ? (int) $messageId : $messageId)->delete();

            return;
        }

        if ($channelId === '') {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentOwnerRequired);
        }

        $identity = $this->actors->refOf($actor);
        $kept = [];
        $tokens = [];

        foreach ($attachments as $attachment) {
            if (! $model->acceptsChatomKey($attachment->url) || isset($tokens[$attachment->url])) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentNotValidated);
            }
            $tokens[$attachment->url] = $model->getKeyType() === 'int' ? (int) $attachment->url : $attachment->url;
        }

        // Lock in key order even when two requests list the same uploads in reverse.
        $stagedById = $model->newQuery()
            ->whereKey(array_values($tokens))
            ->orderBy($model->getKeyName())
            ->lockForUpdate()
            ->get()
            ->keyBy($model->getKeyName());

        foreach ($attachments as $position => $attachment) {
            $staged = $stagedById->get($attachment->url);

            if (! $staged instanceof Attachment
                // A bigint space reads its key columns back as integers; the command carries them as strings.
                || StoredValue::string($staged->channel_id) !== $channelId
                || $staged->actor_type !== $identity->type
                || $staged->actor_id !== $identity->id
                || $staged->type !== $attachment->type
                || $staged->size_bytes !== $attachment->sizeBytes
                || ! is_string($staged->storage_key)
                || $staged->storage_key === ''
                || ($staged->state !== MediaState::Validated
                    && ($staged->state !== MediaState::Finalized || StoredValue::string($staged->message_id) !== $messageId))) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentNotValidated);
            }

            if ($staged->state === MediaState::Validated) {
                $staged->fill([
                    'message_id' => $messageId,
                    'state' => MediaState::Finalized,
                    'url' => $this->publicLocator($staged, $resolvedSpace),
                ]);
            }

            $staged->setAttribute('position', $position);
            $staged->save();

            $kept[] = $staged->getKey();
        }

        $model->newQuery()
            ->where('message_id', $model->getKeyType() === 'int' ? (int) $messageId : $messageId)
            ->tap(static fn (Builder $query) => $query->getQuery()->whereNotIn($model->getKeyName(), $kept))
            ->delete();
    }

    /**
     * The public wire url of a finalized attachment: the driver's address for the
     * stored key, or the stored value itself when the driver cannot derive one or
     * the row still holds a url locator (written before keys were stored).
     */
    private function publicLocator(Attachment $staged, Space $space): string
    {
        $key = (string) $staged->storage_key;

        if (str_contains($key, '://')) {
            return $key;
        }

        $name = ($staged->storage_driver !== null && $staged->storage_driver !== '' ? $staged->storage_driver : null) ?? $space->driverOverride('storage');
        $driver = $this->manager->storageDriver($name);

        return $driver instanceof AddressableStorageDriver ? $driver->locator($key) : $key;
    }

    /**
     * A fresh model instance of the space's bound attachment class. Resolving the
     * class through the space registry (not a hardcoded::class) is what makes every
     * operation honour the per-space table/model map.
     *
     * @return array{0: Attachment, 1: Space}
     */
    private function query(?string $space): array
    {
        $spaceId = SpaceId::from($space ?? 'default');
        $resolved = $this->spaces->get($spaceId);

        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $attachment = new $class;
        $this->transactions->assertSame(space: $spaceId, model: $attachment);

        return [$attachment, $resolved];
    }
}
