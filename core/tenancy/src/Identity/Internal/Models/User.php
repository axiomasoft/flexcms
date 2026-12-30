<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Identity\Internal\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * Tenant-DB projection of `root_identities` onto canonical `core/identity` `users`.
 * Cannot extend `FlexCMS\Foundation\Database\Laravel\BaseModel`: `id` is external
 * (= root_identities.id, no generated default).
 *
 * @property string $id
 * @property string $installation_id
 * @property string $email
 * @property string $name
 * @property ?string $password
 * @property bool $is_active
 * @property int $version
 * @property ?CarbonImmutable $revoked_at
 */
#[Internal]
final class User extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $hidden = [
        'password',
        'mfa_secret',
    ];

    protected $fillable = [
        'id',
        'installation_id',
        'email',
        'name',
        'password',
        'is_active',
        'version',
        'revoked_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'version' => 'integer',
        'revoked_at' => 'immutable_datetime',
    ];
}
