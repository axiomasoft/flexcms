<?php

declare(strict_types=1);

namespace Chatom\Attachments\Testing;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Data\ChannelId;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Test fixture for send semantics; no bytes are written by this fixture. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class StagedAttachment
{
    public static function forChannel(AttachmentData $data, Actor $sender, ChannelId $channel, ?string $space = null): AttachmentData
    {
        $resolved = resolve(SpaceDefinitions::class)->get(SpaceId::from($space ?? 'default'));
        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $identity = resolve(ActorDirectory::class)->refOf($sender);

        $row = $class::query()->create([
            'message_id' => null,
            'channel_id' => $channel->value,
            'actor_type' => $identity->type,
            'actor_id' => $identity->id,
            'state' => MediaState::Validated,
            'storage_key' => $data->url,
            'url' => 'staging',
            'type' => $data->type,
            'size_bytes' => $data->sizeBytes,
            'name' => $data->name,
            'meta' => $data->meta === [] ? null : $data->meta,
        ]);
        $row->url = StoredValue::string($row->getKey());
        $row->save();

        return new AttachmentData(
            type: $data->type,
            url: StoredValue::string($row->getKey()),
            sizeBytes: $data->sizeBytes,
            name: $data->name,
            meta: $data->meta,
        );
    }
}
