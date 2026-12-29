<?php

declare(strict_types=1);

namespace Chatom\Poll\Models\Internal;

use Chatom\Poll\Internal\Models\BindsSchemaSpace;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * The poll INSTANCE child row (`chatom_polls`), keyed by the document
 * node's instance_id and created by core's PersistExtensionNodeState / ExtensionChildWriter.
 * Thin, mirroring the Attachment / Reaction / CounterExtension child models:
 * HasChatomKey, $guarded, a message() relation through the config model map, casts
 * for the jsonb `data` and the smallint `version`.
 *
 * The `data` column holds the DENORMALIZED AGGREGATE state (like reaction_summary),
 * the exact shape the renderer and the `extension.updated` broadcast carry:
 *
 *   { tallies: { <optionId>: <count> }, totalVotes: <int> }
 *
 * The individual ballots live in the sibling `chatom_poll_votes` table (PollVote);
 * PollHandler recomputes this aggregate from those rows on every vote. The table is
 * created by this package's migration through the immutable poll baseline step,
 * so the column shape never drifts from the shared stateful-extension schema.
 *
 * @property string $message_id
 * @property string $instance_id
 * @property int $version
 * @property array<string, mixed>|null $data
 * @property string|null $source_type
 * @property string|null $source_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class PollExtension extends Model
{
    use BindsSchemaSpace, HasChatomKey {
        BindsSchemaSpace::chatomIdStrategyKey insteadof HasChatomKey;
        BindsSchemaSpace::chatomSpaceId insteadof HasChatomKey;
        BindsSchemaSpace::getConnectionName insteadof HasChatomKey;
    }

    /**
     * The default-space poll instance table. A multi-space deployment resolves its
     * physical name through that space's table map / prefix instead; a single-space
     * package pins one default-space name here, like CounterExtension.
     */
    public const string LOGICAL = 'polls';

    public function schemaSpace(): SchemaSpace
    {
        return $this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve();
    }

    protected $guarded = [];

    /**
     * The individual ballots cast for this poll instance — the rows PollHandler
     * upserts and recomputes the `data` aggregate from.
     *
     * @return HasMany<PollVote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(related: PollVote::class, foreignKey: 'poll_instance_id', localKey: 'id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'data' => 'array',
        ];
    }
}
