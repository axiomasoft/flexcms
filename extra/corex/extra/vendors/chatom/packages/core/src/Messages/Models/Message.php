<?php

declare(strict_types=1);

namespace Chatom\Messages\Models;

use BackedEnum;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Chatom\Spaces\Models\Concerns\ResolvesConfiguredModel;
use Chatom\Support\Internal\Models\Concerns\HasExtraData;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A message posted to a channel: its kind, body, acceptance status and the
 * threading / reply pointers.
 *
 * @property array<string, mixed>|null $extra_data
 * @property string $sender_type
 * @property int|string $sender_id
 * @property int|string $channel_id
 * @property Carbon|null $created_at
 * @property MessageType $type
 * @property array<string, mixed>|null $content
 * @property string|null $body
 * @property MessageStatus $status
 * @property bool $silent
 * @property int $position
 * @property BackedEnum $position_source
 * @property int $revision
 * @property string|null $client_message_id
 * @property array<string, mixed>|null $reaction_summary
 * @property Carbon|null $edited_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $updated_at
 * @property int|string|null $reply_to_id
 * @property int|string|null $parent_id
 * @property int|string|null $thread_root_id
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class Message extends Model
{
    use HasChatomKey;
    use HasExtraData;
    use ResolvesConfiguredModel;
    use SoftDeletes;

    protected $guarded = [];

    /**
     * Base entity key for per-space subclasses. Unused on the default
     * space, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'messages';

    protected static function configuredModelClass(): string
    {
        $class = static::chatomSettings(StorageSettings::class)->model('message');
        assert(is_a($class, self::class, true));

        return $class;
    }

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('messages');
    }

    protected static function booted(): void
    {
        static::creating(function (Message $message): void {
            if ($message->getAttribute('position') !== null) {
                return;
            }

            $channelId = $message->getAttribute('channel_id');

            if ($channelId === null || $channelId === '') {
                return;
            }

            $next = Values::integer(static::query()
                ->where('channel_id', $channelId)
                ->max('position')) + 1;

            $message->setAttribute('position', max(1, $next));
            $message->setAttribute('position_source', $message->getAttribute('position_source') ?? PositionSource::Commit);
            $message->setAttribute('revision', $message->getAttribute('revision') ?? 1);
        });
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        /** @var class-string<Channel> $related */
        $related = $this->chatomRelatedModel('channel');

        return $this->belongsTo(related: $related, foreignKey: 'channel_id');
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function replyTo(): BelongsTo
    {
        /** @var class-string<Message> $related */
        $related = $this->chatomRelatedModel('message');

        return $this->belongsTo(related: $related, foreignKey: 'reply_to_id');
    }

    /**
     * @return HasMany<Reaction, $this>
     */
    public function reactions(): HasMany
    {
        /** @var class-string<Reaction> $related */
        $related = $this->chatomRelatedModel('reaction');

        return $this->hasMany(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MessageType::class,
            'content' => 'array',
            'status' => MessageStatus::class,
            'silent' => 'boolean',
            'position' => 'integer',
            'position_source' => PositionSource::class,
            'revision' => 'integer',
            'reaction_summary' => 'array',
            'edited_at' => 'datetime',
        ];
    }
}
