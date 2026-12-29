<?php

declare(strict_types=1);

namespace Chatom\Pins\Models;

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Chatom\Spaces\Models\Concerns\ResolvesConfiguredModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A pin within a channel.
 *
 * @property Carbon $pinned_at
 * @property int|string $message_id
 * @property int|string $channel_id
 * @property string $pinned_by_type
 * @property int|string $pinned_by_id
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class Pin extends Model
{
    use HasChatomKey;
    use ResolvesConfiguredModel;

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = [];

    /**
     * Base entity key for per-space subclasses. Unused on the default
     * space, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'pins';

    protected static function configuredModelClass(): string
    {
        $class = static::chatomSettings(StorageSettings::class)->model('pin');
        assert(is_a($class, self::class, true));

        return $class;
    }

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('pins');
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
    public function message(): BelongsTo
    {
        /** @var class-string<Message> $related */
        $related = $this->chatomRelatedModel('message');

        return $this->belongsTo(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pinned_at' => 'datetime',
        ];
    }
}
