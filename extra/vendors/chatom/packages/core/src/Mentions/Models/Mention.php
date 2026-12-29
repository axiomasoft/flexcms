<?php

declare(strict_types=1);

namespace Chatom\Mentions\Models;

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
 * A record that an actor was mentioned in a message.
 *
 * @property Carbon|null $created_at
 * @property int|string $message_id
 * @property string $actor_type
 * @property int|string $actor_id
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class Mention extends Model
{
    use HasChatomKey;
    use ResolvesConfiguredModel;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * Base entity key for per-space subclasses. Unused on the default
     * space, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'mentions';

    protected static function configuredModelClass(): string
    {
        $class = static::chatomSettings(StorageSettings::class)->model('mention');
        assert(is_a($class, self::class, true));

        return $class;
    }

    public function getTable(): string
    {
        return static::chatomSettings(StorageSettings::class)->table('mentions');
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
            'created_at' => 'datetime',
        ];
    }
}
