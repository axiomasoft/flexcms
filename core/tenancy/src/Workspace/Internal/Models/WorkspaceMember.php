<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Workspace\Internal\Models;

use Carbon\CarbonImmutable;
use FlexCMS\Tenancy\Identity\Laravel\UserRelations;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Packman\Attributes\Internal;

/**
 * `wsp_workspace_members` — fast admission flag for the resolver (403
 * without an active row); roles are NOT stored here (flexcms/access owns
 * aut_role_assignments). No soft deletes — the table carries no
 * `deleted_at`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $status
 * @property bool $is_default
 * @property CarbonImmutable $joined_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Internal]
final class WorkspaceMember extends Model
{
    use HasUuids;

    protected $table = 'wsp_workspace_members';

    /** @var list<string> */
    protected $fillable = ['workspace_id', 'user_id', 'status', 'is_default', 'joined_at'];

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<covariant Model, $this> */
    public function user(): BelongsTo
    {
        return UserRelations::belongsTo(model: $this, foreignKey: 'user_id', ownerKey: null, relation: 'user');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'joined_at' => 'datetime'];
    }
}
