<?php

declare(strict_types=1);

namespace Chatom\Channels\Models;

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Chatom\Spaces\Models\Concerns\ResolvesConfiguredModel;
use Chatom\Support\Internal\Models\Concerns\HasExtraData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A channel container on the default space: its type, settings and the
 * denormalised last-message pointer used for list ordering. Soft-deleted (a
 * deleted_at tombstone) so delete() is reversible and consistent with messages.
 *
 * @property string $created_by_type
 * @property int|string $created_by_id
 * @property string $type
 * @property string|null $name
 * @property string|null $title
 * @property array<string, mixed>|null $settings
 * @property bool $frozen
 * @property Carbon|null $last_message_at
 * @property int $next_message_position
 * @property int $member_count
 * @property int $revision
 * @property Carbon|null $archived_at
 * @property Carbon|null $locked_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|string|null $last_message_id
 * @property array<string, mixed>|null $extra_data
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class Channel extends Model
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
    protected string $chatomEntity = 'channels';

    protected static function configuredModelClass(): string
    {
        $class = static::chatomSettings(StorageSettings::class)->model('channel');
        assert(is_a($class, self::class, true));

        return $class;
    }

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('channels');
    }

    /**
     * @return HasMany<ChannelMember, $this>
     */
    public function members(): HasMany
    {
        /** @var class-string<ChannelMember> $related */
        $related = $this->chatomRelatedModel('member');

        return $this->hasMany(related: $related, foreignKey: 'channel_id');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        /** @var class-string<Message> $related */
        $related = $this->chatomRelatedModel('message');

        return $this->hasMany(related: $related, foreignKey: 'channel_id');
    }

    /**
     * @return HasMany<Pin, $this>
     */
    public function pins(): HasMany
    {
        /** @var class-string<Pin> $related */
        $related = $this->chatomRelatedModel('pin');

        return $this->hasMany(related: $related, foreignKey: 'channel_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'frozen' => 'boolean',
            'last_message_at' => 'datetime',
            'next_message_position' => 'integer',
            'member_count' => 'integer',
            'revision' => 'integer',
            'archived_at' => 'datetime',
            'locked_at' => 'datetime',
        ];
    }
}
