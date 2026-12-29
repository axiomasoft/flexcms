<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final readonly class AttachmentPurgeMember implements MessagePurgeMember
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private SpaceTransactions $transactions,
        private ChatManager $manager,
    ) {}

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        return false;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        $resolved = $this->spaces->get($space);
        $resolvedId = SpaceId::from($resolved->getId());
        $connection = $this->transactions->connection($resolvedId);
        $table = $resolved->table('attachments');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return;
        }

        /** @var class-string<Attachment> $attachmentModel */
        $attachmentModel = $resolved->model('attachment');
        $model = class_exists($attachmentModel) ? new $attachmentModel : null;

        if (! $model instanceof Attachment || $model->getTable() !== $table) {
            // A core-only install has no attachment model or storage driver, and a space without a model of its own
            // would read the default space's attachments table instead. A leftover attachment table from an earlier
            // install must retain its rows and bytes until a model of the space is available to purge them.
            if ($connection->table($table)->where('message_id', $message->id->value)->exists()) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentPurgeBlocked);
            }

            return;
        }

        if (! $model->acceptsChatomKey($message->id->value)) {
            return;
        }

        $messageKey = $model->getKeyType() === 'int' ? (int) $message->id->value : $message->id->value;

        /** @var Collection<int,Attachment> $items */
        $items = $model->newQuery()->where('message_id', $messageKey)->get();
        foreach ($items as $attachment) {
            if ($attachment->state !== MediaState::Deleted) {
                $locator = ($attachment->storage_key !== null && $attachment->storage_key !== '' ? $attachment->storage_key : null) ?? $attachment->url;

                if ($locator !== '') {
                    $name = ($attachment->storage_driver !== null && $attachment->storage_driver !== '' ? $attachment->storage_driver : null) ?? $resolved->driverOverride('storage');
                    $driver = $this->manager->storageDriver($name);

                    if (! $driver->delete($locator)) {
                        throw new MessageRejectedException(reason: RejectionCode::AttachmentDeleteFailed);
                    }
                }
            }

            $attachment->delete();
        }
    }
}
