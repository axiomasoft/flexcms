<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Data\FileReference;
use Packman\Attributes\Internal;

/**
 * The attachments module as the provider of message files: one batch read of the space's own attachments table.
 * A space without an attachment model of its own (its model would read another table) has no files here.
 *
 * @internal
 */
#[Internal]
final readonly class AttachmentFileSource implements MessageFileSource
{
    public function files(Space $space, array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }

        /** @var class-string<Attachment> $class */
        $class = $space->model('attachment');

        if (! class_exists($class)) {
            return [];
        }

        $model = new $class;

        if ($model->getTable() !== $space->table('attachments')) {
            return [];
        }

        $keys = [];
        foreach ($messageIds as $id) {
            if ($model->acceptsChatomKey($id)) {
                $keys[] = $model->getKeyType() === 'int' ? (int) $id : $id;
            }
        }

        if ($keys === []) {
            return [];
        }

        $files = [];

        foreach ($model->newQuery()->whereIn('message_id', $keys)->orderBy('position')->oldest()->orderBy($model->getKeyName())->get() as $attachment) {
            $messageId = StoredValue::string($attachment->message_id);
            $index = count($files[$messageId] ?? []);
            $finalized = $attachment->state === MediaState::Finalized;

            $files[$messageId][] = new FileReference(
                index: $index,
                kind: $attachment->type,
                url: $finalized ? $attachment->url : StoredValue::string($attachment->getKey()),
                sizeBytes: $attachment->size_bytes,
                name: $attachment->name,
                meta: $attachment->meta ?? [],
            );
        }

        return $files;
    }
}
