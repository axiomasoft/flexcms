<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Models;

use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * An append-only audit row of a MODERATOR action on a forum post — one row in
 * `chatom_forum_moderation` per decision (hide, restore, resolve-flag). It records
 * WHAT changed (action, optional reason_code + note), WHO did it (actor_id) and the
 * status TRANSITION (prev_status -> new_status), so the moderation history is
 * reconstructible without mutating the post itself.
 *
 * This table is APPEND-ONLY: rows are never updated or deleted, they accrete. A hide
 * writes prev='sent'/'read'/... new='hidden'; a restore writes prev='hidden'
 * new=<the visible value it is restored to>. The community FLAG (chatom_forum_flags)
 * is a separate signal — this table is the moderator DECISION log.
 *
 * @property int|string $id
 * @property int|string $message_id
 * @property string $action
 * @property string|null $reason_code
 * @property string|null $note
 * @property string $actor_type
 * @property string $actor_id
 * @property string|null $prev_status
 * @property string|null $new_status
 * @property Carbon|null $created_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumModerationAction extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }

    protected string $forumTable = 'moderation';

    public const string ACTION_HIDE = 'hide';

    public const string ACTION_RESTORE = 'restore';

    public const string ACTION_RESOLVE_FLAG = 'resolve_flag';

    /**
     * Append-only: the audit row keeps only created_at, never updated_at.
     */
    public const UPDATED_AT = null;

    /**
     * Server-built allow-list (security canon): audit rows are written by the store
     * repository from a typed command, never mass-filled from raw request data.
     *
     * @var list<string>
     */
    protected $fillable = [
        'message_id',
        'action',
        'reason_code',
        'note',
        'actor_type',
        'actor_id',
        'prev_status',
        'new_status',
    ];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * Restrict to the audit trail of a single post, most recent first.
     *
     * @param  Builder<ForumModerationAction>  $query
     * @return Builder<ForumModerationAction>
     */
    public function scopeForMessage(Builder $query, string $messageId): Builder
    {
        return $query->where('message_id', $messageId)->latest('created_at');
    }
}
