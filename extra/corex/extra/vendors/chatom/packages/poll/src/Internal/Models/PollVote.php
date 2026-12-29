<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Models;

use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * One ballot in a poll: a single (poll instance, voter, option) row in
 * `chatom_poll_votes`. The source of truth the aggregate tally is recomputed from —
 * exactly as ReactionService recomputes reaction_summary from the reaction rows.
 *
 * The unique key is (poll_instance_id, actor_id, option_id): one row per option per
 * voter, so a user MAY hold several rows on a multiselect poll (one per chosen
 * option), while single-select is enforced in PollHandler by clearing the voter's
 * prior rows before inserting the new one. Re-voting the SAME option toggles the row
 * off (multiselect) or is a no-op (single-select) — the transition-or-noop seam.
 *
 * @property string $poll_instance_id
 * @property string $actor_type
 * @property string $actor_id
 * @property string $option_id
 * @property Carbon|null $created_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class PollVote extends Model
{
    use BindsSchemaSpace, HasChatomKey {
        BindsSchemaSpace::chatomIdStrategyKey insteadof HasChatomKey;
        BindsSchemaSpace::chatomSpaceId insteadof HasChatomKey;
        BindsSchemaSpace::getConnectionName insteadof HasChatomKey;
    }

    public const string LOGICAL = 'poll_votes';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return BelongsTo<PollExtension, $this>
     */
    public function poll(): BelongsTo
    {
        return $this->belongsTo(related: PollExtension::class, foreignKey: 'poll_instance_id', ownerKey: 'id');
    }
}
