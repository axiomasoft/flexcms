<?php

declare(strict_types=1);

namespace Chatom\Members\Models;

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Chatom\Spaces\Models\Concerns\ResolvesConfiguredModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Participation of an actor in a channel: their role, watermark and the
 * denormalised unread counter.
 *
 * @property int|string $channel_id
 * @property string $actor_type
 * @property int|string $actor_id
 * @property Carbon|null $joined_at
 * @property MemberRole $channel_role
 * @property int $revision
 * @property int $notification_join_position
 * @property Carbon $joined_at
 * @property Carbon|null $left_at
 * @property Carbon|null $muted_until
 * @property Carbon|null $last_read_at
 * @property int|null $last_read_position
 * @property bool $notifications
 * @property int|string|null $last_read_message_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class ChannelMember extends Model
{
    use HasChatomKey;
    use ResolvesConfiguredModel;

    protected $guarded = [];

    /**
     * Base entity key for per-space subclasses. Unused on the default
     * space, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'members';

    protected static function configuredModelClass(): string
    {
        $class = static::chatomSettings(StorageSettings::class)->model('member');
        assert(is_a($class, self::class, true));

        return $class;
    }

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('members');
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel_role' => MemberRole::class,
            'revision' => 'integer',
            'notification_join_position' => 'integer',
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
            'muted_until' => 'datetime',
            'last_read_at' => 'datetime',
            'last_read_position' => 'integer',
            'notifications' => 'boolean',
        ];
    }
}
